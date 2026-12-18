<?php

namespace App\Services;

use App\Enums\AllocationStatus;
use App\Enums\InvoiceStatus;
use App\Models\Claim;
use App\Models\Invoice;
use App\Models\WorkOrderAllocation;
use App\Support\Decimal;
use App\Support\Format;
use Illuminate\Support\Collection;

/**
 * Invariantes del reparto (SIN-05, historial 2.184): lo que tiene que valer siempre para que ninguna porción quede
 * facturada dos veces. Solo lectura: informa y no corrige (D-01b). Lo usan los tests, el script de concurrencia
 * (`tests/Manual/billing_concurrency.php`) y el comando `claims:check-allocations`.
 *
 *   I-1  una OT tiene como máximo una versión confirmada y un borrador
 *   I-2  ninguna versión sustituida tiene facturado neto (R-1)
 *   I-3  ninguna porción está facturada, en facturas emitidas y neta de notas de crédito, por más de su importe (R8)
 *   I-4  un cliente tiene como máximo una factura vigente por versión
 *   I-5  los deducibles de los repartos confirmados de un siniestro no superan el deducible del siniestro
 */
class AllocationIntegrityService
{
    public function __construct(
        protected AllocationBillingService $allocationBilling
    ) {}

    /**
     * @return array<int, array{invariant: string, claim: ?string, work_order: ?string, version: ?int, detail: string}>
     */
    public function findings(): array
    {
        $allocations = WorkOrderAllocation::with(['claim', 'workOrder'])->orderBy('id')->get();

        return [
            ...$this->versionsPerWorkOrder($allocations),
            ...$this->supersededWithNetBilling($allocations),
            ...$this->portionsOverBilled($allocations),
            ...$this->invoicesPerClient($allocations),
            ...$this->deductiblePerClaim($allocations),
        ];
    }

    /** I-1 */
    private function versionsPerWorkOrder(Collection $allocations): array
    {
        $findings = [];

        foreach ($allocations->groupBy('work_order_id') as $versions) {
            $first = $versions->first();

            foreach ([[AllocationStatus::CONFIRMED, 'confirmadas'], [AllocationStatus::DRAFT, 'en borrador']] as [$status, $label]) {
                $count = $versions->where('status', $status)->count();

                if ($count > 1) {
                    $findings[] = $this->finding('I-1', $first, null, "La OT tiene {$count} versiones del reparto {$label}.");
                }
            }
        }

        return $findings;
    }

    /** I-2 (R-1) */
    private function supersededWithNetBilling(Collection $allocations): array
    {
        $findings = [];

        foreach ($allocations->where('status', AllocationStatus::SUPERSEDED) as $allocation) {
            foreach ($this->allocationBilling->pendingInvoices($allocation) as $invoice) {
                $findings[] = $this->finding('I-2', $allocation, $allocation->version,
                    'La versión sustituida tiene facturado neto en la factura '.($invoice['number'] ?? "#{$invoice['invoice_id']} (borrador)").' de '.$invoice['customer_name'].'.');
            }
        }

        return $findings;
    }

    /** I-3 (R8) */
    private function portionsOverBilled(Collection $allocations): array
    {
        $findings = [];

        foreach ($allocations->where('status', '!=', AllocationStatus::DRAFT) as $allocation) {
            $billed = $this->allocationBilling->billedByLine($allocation, issuedOnly: true);

            foreach ($allocation->lines()->get() as $line) {
                $amount = Decimal::of($line->amount, 2);
                $net = $billed[$line->id] ?? '0.00';

                if (bccomp($net, $amount, 2) > 0) {
                    $findings[] = $this->finding('I-3', $allocation, $allocation->version,
                        "La porción {$line->id} ({$line->portion_type->label()}) está facturada por ".Format::money($net).' y su importe es '.Format::money($amount).' (sin IVA).');
                }
            }
        }

        return $findings;
    }

    /** I-4 */
    private function invoicesPerClient(Collection $allocations): array
    {
        $byId = $allocations->keyBy('id');

        return Invoice::whereNotNull('allocation_id')
            ->whereIn('status', InvoiceStatus::currentStatuses())
            ->selectRaw('allocation_id, client_id, count(*) as invoices')
            ->groupBy('allocation_id', 'client_id')
            ->havingRaw('count(*) > 1')
            ->get()
            ->map(fn ($row) => $this->finding('I-4', $byId[$row->allocation_id] ?? null, $byId[$row->allocation_id]?->version,
                "El cliente {$row->client_id} tiene {$row->invoices} facturas vigentes de esta versión."))
            ->all();
    }

    /** I-5 */
    private function deductiblePerClaim(Collection $allocations): array
    {
        $findings = [];

        foreach ($allocations->where('status', AllocationStatus::CONFIRMED)->groupBy('claim_id') as $confirmed) {
            $claim = $confirmed->first()->claim;

            if ($claim === null || $claim->deductible_amount === null) {
                continue;
            }

            $sum = $confirmed->reduce(fn (string $total, WorkOrderAllocation $a) => bcadd($total, (string) ($a->deductible_amount ?? '0'), 2), '0.00');

            if (bccomp($sum, (string) $claim->deductible_amount, 2) > 0) {
                $findings[] = [
                    'invariant' => 'I-5',
                    'claim' => $claim->code,
                    'work_order' => $confirmed->map(fn (WorkOrderAllocation $a) => $a->workOrder?->code)->filter()->implode(', '),
                    'version' => null,
                    'detail' => 'Los repartos confirmados suman un deducible de '.Format::money($sum).' y el del siniestro es '.Format::money($claim->deductible_amount).'.',
                ];
            }
        }

        return $findings;
    }

    private function finding(string $invariant, ?WorkOrderAllocation $allocation, ?int $version, string $detail): array
    {
        return [
            'invariant' => $invariant,
            'claim' => $allocation?->claim?->code,
            'work_order' => $allocation?->workOrder?->code,
            'version' => $version,
            'detail' => $detail,
        ];
    }
}
