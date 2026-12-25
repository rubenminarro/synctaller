<?php

namespace App\Services;

use App\Enums\AllocationPortionType;
use App\Enums\BudgetItemResponsibility;
use App\Enums\BudgetStatus;
use App\Enums\ClaimStatus;
use App\Enums\InsurerAuthorizationStatus;
use App\Enums\InvoiceRecipientType;
use App\Enums\InvoiceStatus;
use App\Enums\WorkOrderStatus;
use App\Models\Budget;
use App\Models\BudgetClientAcceptance;
use App\Models\Claim;
use App\Models\InsurerAuthorization;
use App\Models\Invoice;
use App\Models\WorkOrder;
use App\Models\WorkOrderAllocation;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Resumen económico de un siniestro (M11): de lo presupuestado a lo cobrado, sobre
 * todos los presupuestos y OT de su recepción (también los complementarios).
 *
 *   budgets     presupuestado, autorizado y aceptado por el dueño (sin IVA)
 *   allocations repartos confirmados del siniestro (sin IVA)
 *   billing     facturas vigentes: facturado neto de notas de crédito, cobrado y saldo (con IVA)
 *
 * Los dos primeros bloques van sin IVA y el tercero con IVA: no se mezclan. Cada
 * bloque se arma solo si quien consulta puede verlo. Solo lectura.
 */
class ClaimSummaryService
{
    public const BUDGETS = 'budgets';

    public const ALLOCATIONS = 'allocations';

    public const BILLING = 'billing';

    /** Sin bloque propio: habilita la alerta de los requisitos pendientes (SIN-03, regla 17). */
    public const REQUIREMENTS = 'requirements';

    /** Siniestros que el reporte carga juntos: acota la memoria sin volver a una consulta por siniestro (R-5). */
    private const CHUNK = 500;

    public function __construct(
        protected OwnerShareService $ownerShare,
        protected AllocationBillingService $allocationBilling,
        protected InsurerAuthorizationService $authorizations,
        protected InsurerRequirementService $requirements
    ) {}

    /**
     * @param  string[]  $blocks  bloques visibles (BUDGETS, ALLOCATIONS, BILLING)
     */
    public function summary(Claim $claim, array $blocks): array
    {
        return $this->summaries($claim->newCollection([$claim]), $blocks)[$claim->id];
    }

    /**
     * El resumen de cada siniestro, por id. Lee los datos de todos juntos (R-5, docs/diseno-r5.md): la cantidad de consultas no
     * depende de cuántos son.
     *
     * @param  EloquentCollection<int, Claim>  $claims
     * @param  string[]  $blocks
     * @return Collection<int, array<string, mixed>>
     */
    private function summaries(EloquentCollection $claims, array $blocks): Collection
    {
        $claims->loadMissing(['insurer.client', 'reception.vehicle', 'reception.client']);
        $receptionIds = $claims->pluck('reception_id')->unique();
        $workOrders = WorkOrder::whereIn('reception_id', $receptionIds)
            ->where('status', '!=', WorkOrderStatus::CANCELLED)
            ->with(['budget.items', 'confirmedAllocation.lines'])
            ->orderBy('id')
            ->get();
        $withBilling = in_array(self::BILLING, $blocks, true);
        $budgets = in_array(self::BUDGETS, $blocks, true) ? $this->loadBudgets($receptionIds) : null;
        $invoices = $withBilling ? $this->loadInvoices($workOrders) : null;
        $fullyInvoiced = $withBilling ? $this->allocationBilling->fullyInvoiced($workOrders->pluck('confirmedAllocation')->filter()) : collect();
        $expired = $this->authorizations
            ->expiredForClaims($claims->where('status', ClaimStatus::OPEN)->pluck('id')->all())
            ->groupBy('claim_id');
        $workOrders = $workOrders->groupBy('reception_id');

        return $claims->toBase()->mapWithKeys(function (Claim $claim) use ($blocks, $workOrders, $budgets, $invoices, $fullyInvoiced, $expired) {
            $claimWorkOrders = ($workOrders[$claim->reception_id] ?? collect())->toBase();
            $data = ['claim' => $this->header($claim)];

            if ($budgets !== null) {
                $data['budgets'] = $this->budgets($claim, $budgets[$claim->reception_id] ?? collect());
            }

            if (in_array(self::ALLOCATIONS, $blocks, true)) {
                $data['allocations'] = $this->allocations($claim, $claimWorkOrders);
            }

            if ($invoices !== null) {
                $data['billing'] = $this->billing($claim, $claimWorkOrders
                    ->flatMap(fn (WorkOrder $workOrder) => $invoices[$workOrder->id] ?? [])
                    ->sortBy('id')
                    ->values());
            }

            $data['alerts'] = $this->alerts($claim, $claimWorkOrders, $blocks, $expired[$claim->id] ?? collect(), $fullyInvoiced);

            return [$claim->id => $data];
        });
    }

    /**
     * Presupuestos no cancelados con su última aceptación y sus autorizaciones vigentes, por recepción.
     *
     * @return Collection<int, Collection<int, array{budget: Budget, acceptance: ?BudgetClientAcceptance, authorizations: Collection<int, InsurerAuthorization>}>>
     */
    private function loadBudgets(Collection $receptionIds): Collection
    {
        $budgets = Budget::whereIn('reception_id', $receptionIds)
            ->where('status', '!=', BudgetStatus::CANCELLED)
            ->with([
                'items',
                'parent',
                'insurerAuthorizations' => fn ($q) => $q->where('status', InsurerAuthorizationStatus::CURRENT),
            ])
            ->orderBy('id')
            ->get();
        $acceptances = $this->ownerShare->lastAcceptances($budgets->modelKeys());

        return $budgets->toBase()
            ->map(fn (Budget $budget) => [
                'budget' => $budget,
                'acceptance' => $acceptances[$budget->id] ?? null,
                'authorizations' => $budget->insurerAuthorizations,
            ])
            ->groupBy(fn (array $row) => $row['budget']->reception_id);
    }

    /**
     * Facturas vigentes de las OT, por OT.
     *
     * @return Collection<int, Collection<int, Invoice>>
     */
    private function loadInvoices(Collection $workOrders): Collection
    {
        return Invoice::whereIn('work_order_id', $workOrders->pluck('id'))
            ->whereIn('status', InvoiceStatus::currentStatuses())
            ->with(['payments', 'creditNotes', 'withholdings', 'creditApplications', 'generatedCredits', 'workOrder'])
            ->orderBy('id')
            ->get()
            ->toBase()
            ->groupBy('work_order_id');
    }

    /**
     * Reporte de siniestros (reports/claims): una fila por siniestro con la fecha del siniestro en el período.
     */
    public function report(CarbonInterface $from, CarbonInterface $to, ?int $insurerId, ?ClaimStatus $status): array
    {
        $rows = $this->claimRows($from, $to, $insurerId, $status)->pluck('row');

        $amounts = ['budgeted_insurer', 'authorized_total', 'accepted_owner_amount', 'allocated_insurer', 'allocated_owner',
            'allocated_workshop', 'invoiced_insurer', 'collected_insurer', 'balance_insurer', 'invoiced_customer',
            'collected_customer', 'balance_customer'];

        return [
            'period' => ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()],
            'totals' => [
                'claims_count' => $rows->count(),
                ...collect($amounts)->mapWithKeys(fn (string $key) => [$key => $this->sum($rows->pluck($key))])->all(),
            ],
            'claims' => $rows->values(),
        ];
    }

    /**
     * Las filas de report(), cada una con su siniestro (sin relaciones cargadas) y los ids de las facturas emitidas a la
     * aseguradora, que usa el reporte de aseguradoras.
     *
     * @return Collection<int, array{claim: Claim, row: array<string, mixed>, insurer_invoice_ids: int[]}>
     */
    public function claimRows(CarbonInterface $from, CarbonInterface $to, ?int $insurerId, ?ClaimStatus $status): Collection
    {
        return Claim::query()
            ->whereDate('loss_date', '>=', $from->toDateString())
            ->whereDate('loss_date', '<=', $to->toDateString())
            ->when($insurerId, fn ($q) => $q->where('insurer_id', $insurerId))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderBy('loss_date')
            ->orderBy('id')
            ->get()
            ->chunk(self::CHUNK)
            ->flatMap(function (EloquentCollection $claims) {
                $summaries = $this->summaries($claims, [self::BUDGETS, self::ALLOCATIONS, self::BILLING]);

                return $claims->toBase()->map(fn (Claim $claim) => $this->claimRow($claim->unsetRelations(), $summaries[$claim->id]));
            })
            ->toBase()
            ->values();
    }

    private function claimRow(Claim $claim, array $summary): array
    {
        $billing = collect($summary['billing']['by_recipient'])->keyBy('recipient_type');

        return [
            'claim' => $claim,
            'insurer_invoice_ids' => collect($summary['billing']['invoices'])
                ->where('recipient_type', InvoiceRecipientType::INSURER->value)
                ->where('status', InvoiceStatus::ISSUED->value)
                ->pluck('invoice_id')
                ->all(),
            'row' => [
                'claim_id' => $claim->id,
                'code' => $claim->code,
                'claim_number' => $claim->claim_number,
                'insurer_name' => $summary['claim']['insurer_name'],
                'status' => $claim->status->label(),
                'loss_date' => $claim->loss_date->toDateString(),
                'plate' => $summary['claim']['plate'],
                'deductible_amount' => $summary['claim']['deductible_amount'],
                'budgeted_insurer' => $summary['budgets']['totals']['insurer_amount'],
                'authorized_total' => $summary['budgets']['totals']['authorized_total'],
                'accepted_owner_amount' => $summary['budgets']['totals']['accepted_owner_amount'],
                'allocated_insurer' => $summary['allocations']['totals']['insurer_amount'],
                'allocated_owner' => $summary['allocations']['totals']['owner_amount'],
                'allocated_workshop' => $summary['allocations']['totals']['workshop_amount'],
                'invoiced_insurer' => $billing[InvoiceRecipientType::INSURER->value]['net_invoiced'],
                'collected_insurer' => $billing[InvoiceRecipientType::INSURER->value]['collected'],
                'balance_insurer' => $billing[InvoiceRecipientType::INSURER->value]['balance'],
                'invoiced_customer' => $billing[InvoiceRecipientType::CUSTOMER->value]['net_invoiced'],
                'collected_customer' => $billing[InvoiceRecipientType::CUSTOMER->value]['collected'],
                'balance_customer' => $billing[InvoiceRecipientType::CUSTOMER->value]['balance'],
                'alerts_count' => count($summary['alerts']),
            ],
        ];
    }

    private function header(Claim $claim): array
    {
        return [
            'id' => $claim->id,
            'code' => $claim->code,
            'claim_number' => $claim->claim_number,
            'policy_number' => $claim->policy_number,
            'status' => ['value' => $claim->status->value, 'label' => $claim->status->label()],
            'claim_type' => ['value' => $claim->claim_type->value, 'label' => $claim->claim_type->label()],
            'loss_date' => $claim->loss_date->toDateString(),
            'insurer_id' => $claim->insurer_id,
            'insurer_name' => $claim->insurer?->client?->display_name,
            'reception_id' => $claim->reception_id,
            'plate' => $claim->reception?->vehicle?->plate,
            'owner_name' => $claim->reception?->client?->display_name,
            'deductible_amount' => $claim->deductible_amount === null ? null : Decimal::of($claim->deductible_amount, 2),
        ];
    }

    /**
     * Presupuestos no cancelados de la recepción. Los totales suman solo los aprobados (los que pasan a OT).
     */
    private function budgets(Claim $claim, Collection $budgets): array
    {
        $rows = $budgets
            ->map(function (array $loaded) use ($claim) {
                ['budget' => $budget, 'acceptance' => $acceptance] = $loaded;
                $authorization = $loaded['authorizations']->firstWhere('claim_id', $claim->id);
                $insurer = $this->sum($budget->items->where('responsibility', BudgetItemResponsibility::INSURER)->pluck('total'));
                $subtotal = Decimal::of($budget->subtotal, 2);

                return [
                    'budget_id' => $budget->id,
                    'code' => $budget->code,
                    'status' => $budget->status->value,
                    'status_label' => $budget->status->label(),
                    // SIN-01: tipo, presupuesto inicial y envío a la aseguradora ("sin dato" = null).
                    'kind' => $budget->kind->value,
                    'parent_budget_id' => $budget->parent_budget_id,
                    'parent_code' => $budget->parent?->code,
                    'insurer_sent_at' => $budget->insurer_sent_at?->format('Y-m-d'),
                    'subtotal' => $subtotal,
                    'insurer_amount' => $insurer,
                    'owner_amount' => bcsub($subtotal, $insurer, 2),
                    'authorization_version' => $authorization?->version,
                    'authorization_result' => $authorization?->result->label(),
                    'authorized_total' => $authorization ? Decimal::of($authorization->authorized_total, 2) : null,
                    'accepted_owner_amount' => $acceptance ? Decimal::of($acceptance->owner_amount, 2) : null,
                ];
            });

        $approved = $rows->where('status', BudgetStatus::APPROVED->value);

        return [
            'totals' => [
                'budgeted_total' => $this->sum($approved->pluck('subtotal')),
                'insurer_amount' => $this->sum($approved->pluck('insurer_amount')),
                'owner_amount' => $this->sum($approved->pluck('owner_amount')),
                'authorized_total' => $this->sum($approved->pluck('authorized_total')),
                'accepted_owner_amount' => $this->sum($approved->pluck('accepted_owner_amount')),
            ],
            'items' => $rows->values(),
        ];
    }

    /**
     * Repartos confirmados del siniestro, por OT.
     */
    private function allocations(Claim $claim, Collection $workOrders): array
    {
        $rows = $workOrders->map(function (WorkOrder $workOrder) use ($claim) {
            $allocation = $this->confirmedAllocation($workOrder, $claim);
            $portion = fn (callable $filter) => $allocation
                ? $this->sum($allocation->lines->filter(fn ($line) => $filter($line->portion_type))->pluck('amount'))
                : '0.00';

            return [
                'work_order_id' => $workOrder->id,
                'work_order_code' => $workOrder->code,
                'work_order_status' => $workOrder->status->label(),
                'requires_allocation' => $this->hasInsurerItems($workOrder),
                'allocation_version' => $allocation?->version,
                'insurer_amount' => $portion(fn ($type) => $type === AllocationPortionType::INSURER_COVERED),
                'owner_amount' => $portion(fn ($type) => $type->isOwner()),
                'workshop_amount' => $portion(fn ($type) => $type === AllocationPortionType::WORKSHOP_ABSORBED),
                'deductible_amount' => $allocation?->deductible_amount === null ? null : Decimal::of($allocation->deductible_amount, 2),
            ];
        });

        $deductible = $this->sum($rows->pluck('deductible_amount'));

        return [
            'totals' => [
                'insurer_amount' => $this->sum($rows->pluck('insurer_amount')),
                'owner_amount' => $this->sum($rows->pluck('owner_amount')),
                'workshop_amount' => $this->sum($rows->pluck('workshop_amount')),
                'deductible_amount' => $deductible,
                'deductible_fiscal_pending' => bccomp($deductible, '0', 2) > 0 && ! $this->allocationBilling->deductibleInvoiced($claim),
            ],
            'work_orders' => $rows->values(),
        ];
    }

    /**
     * Facturas vigentes de las OT de la recepción, por destinatario: la aseguradora del siniestro o los demás. Los
     * totales suman solo las emitidas; los borradores se listan y se cuentan aparte.
     */
    private function billing(Claim $claim, Collection $invoices): array
    {
        $insurerClientId = $claim->insurer?->client_id;
        $invoices = $invoices
            ->map(function (Invoice $invoice) use ($insurerClientId) {
                $type = $invoice->client_id === $insurerClientId ? InvoiceRecipientType::INSURER : InvoiceRecipientType::CUSTOMER;
                $issued = $invoice->status === InvoiceStatus::ISSUED;

                return [
                    'invoice_id' => $invoice->id,
                    'number' => $invoice->number,
                    // COB-08: la de anticipo suma con la final, que va por la diferencia.
                    'kind' => $invoice->kind->value,
                    'status' => $invoice->status->value,
                    'status_label' => $invoice->status->label(),
                    'work_order_code' => $invoice->workOrder?->code,
                    'recipient_type' => $type->value,
                    'recipient_label' => $type->label(),
                    'customer_name' => $invoice->customer_name,
                    'condition' => $invoice->condition->label(),
                    'total' => Decimal::of($invoice->total, 2),
                    'credited_total' => $issued ? $invoice->creditedTotal() : '0.00',
                    'paid_total' => $issued ? $invoice->paidTotal() : '0.00',
                    'withheld_total' => $issued ? $invoice->withheldTotal() : '0.00',
                    'balance' => $issued ? $invoice->balance() : '0.00',
                    'payment_status' => $invoice->paymentStatus()?->label(),
                ];
            });

        $byRecipient = collect(InvoiceRecipientType::cases())->map(function (InvoiceRecipientType $type) use ($invoices) {
            $group = $invoices->where('recipient_type', $type->value);
            $issued = $group->where('status', InvoiceStatus::ISSUED->value);
            $invoiced = $this->sum($issued->pluck('total'));
            $credited = $this->sum($issued->pluck('credited_total'));

            return [
                'recipient_type' => $type->value,
                'recipient_label' => $type->label(),
                'invoices_count' => $issued->count(),
                'drafts_count' => $group->where('status', InvoiceStatus::DRAFT->value)->count(),
                'invoiced_total' => $invoiced,
                'credited_total' => $credited,
                'net_invoiced' => bcsub($invoiced, $credited, 2),
                'collected' => $this->sum($issued->pluck('paid_total')),
                'withheld' => $this->sum($issued->pluck('withheld_total')),
                'balance' => $this->sum($issued->pluck('balance')),
            ];
        });

        return [
            'totals' => [
                'net_invoiced' => $this->sum($byRecipient->pluck('net_invoiced')),
                'collected' => $this->sum($byRecipient->pluck('collected')),
                'withheld' => $this->sum($byRecipient->pluck('withheld')),
                'balance' => $this->sum($byRecipient->pluck('balance')),
            ],
            'by_recipient' => $byRecipient->values(),
            'invoices' => $invoices->values(),
        ];
    }

    /**
     * Lo que falta para cerrar el siniestro, según los bloques visibles.
     *
     * @param  Collection<int, InsurerAuthorization>  $expired  autorizaciones vencidas del siniestro (solo abierto)
     * @param  Collection<int, bool>  $fullyInvoiced  repartos con todas sus porciones facturadas, por id
     * @return string[]
     */
    private function alerts(Claim $claim, Collection $workOrders, array $blocks, Collection $expired, Collection $fullyInvoiced): array
    {
        $alerts = [];

        if ($claim->status === ClaimStatus::OPEN) {
            if ($claim->deductible_amount === null) {
                $alerts[] = 'El deducible del siniestro es desconocido: el reparto no se confirma y la recepción no se entrega hasta informarlo.';
            } elseif (bccomp((string) $claim->deductible_amount, '0', 2) > 0) {
                if (! $this->allocationBilling->netMode($claim)) {
                    $alerts[] = 'El deducible del siniestro es mayor a 0 y no tiene la modalidad neta: no se factura ni se entrega por el flujo habitual (decisión A).';
                } elseif ($claim->deductible_includes_tax === null) {
                    $alerts[] = 'Indique si el deducible del siniestro incluye el IVA: sin eso no se reparte ni se factura.';
                }
            }
        }

        // SIN-03, regla 6: autorización vencida antes de empezar la OT. Solo se señala (P-1).
        foreach ($expired as $authorization) {
            $alerts[] = "La autorización del presupuesto {$authorization->budget->code} venció el {$authorization->valid_until->format('d/m/Y')}: confirme con la aseguradora antes de empezar.";
        }

        // SIN-03, regla 17: requisitos de la aseguradora sin marcar. Nunca bloquean (D-11).
        if ($claim->status !== ClaimStatus::CANCELLED && in_array(self::REQUIREMENTS, $blocks, true)) {
            $pending = $this->requirements->pendingCount($claim);

            if ($pending > 0) {
                $alerts[] = $pending === 1 ? 'Falta 1 requisito de la aseguradora.' : "Faltan {$pending} requisitos de la aseguradora.";
            }
        }

        foreach ($workOrders as $workOrder) {
            if ($workOrder->status !== WorkOrderStatus::COMPLETED || ! $this->hasInsurerItems($workOrder)) {
                continue;
            }

            $allocation = $this->confirmedAllocation($workOrder, $claim);

            if (! $allocation) {
                if (in_array(self::ALLOCATIONS, $blocks, true)) {
                    $alerts[] = "La OT {$workOrder->code} no tiene un reparto confirmado.";
                }
            } elseif (in_array(self::BILLING, $blocks, true) && ! $fullyInvoiced[$allocation->id]) {
                $alerts[] = "Al reparto de la OT {$workOrder->code} le faltan porciones por facturar o emitir.";
            }
        }

        return $alerts;
    }

    /** Como OwnerShareService::hasInsurerItems(), con los ítems ya cargados. */
    private function hasInsurerItems(WorkOrder $workOrder): bool
    {
        return $workOrder->budget !== null && $workOrder->budget->items->contains('responsibility', BudgetItemResponsibility::INSURER);
    }

    private function confirmedAllocation(WorkOrder $workOrder, Claim $claim): ?WorkOrderAllocation
    {
        $allocation = $workOrder->confirmedAllocation;

        return $allocation && $allocation->claim_id === $claim->id ? $allocation : null;
    }

    private function sum(Collection $values): string
    {
        return $values->reduce(fn (string $sum, $value) => bcadd($sum, (string) ($value ?? '0'), 2), '0.00');
    }
}
