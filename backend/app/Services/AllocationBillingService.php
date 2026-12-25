<?php

namespace App\Services;

use App\Enums\AllocationPortionType;
use App\Enums\AllocationStatus;
use App\Enums\ClaimStatus;
use App\Enums\CreditNoteStatus;
use App\Enums\DeductibleBillingMode;
use App\Enums\InvoiceStatus;
use App\Exceptions\AllocationException;
use App\Exceptions\ClaimException;
use App\Exceptions\InvoiceException;
use App\Models\Claim;
use App\Models\Invoice;
use App\Models\InvoiceCreditNoteItem;
use App\Models\InvoiceItem;
use App\Models\WorkOrderAllocation;
use App\Models\WorkOrderAllocationLine;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * Lo facturado de un reparto (M9), por porción y neto de notas de crédito (P10):
 * base de las líneas de facturas vigentes menos la base acreditada. Lo usan la
 * generación y la emisión de las facturas por responsable (R8), la corrección
 * del reparto (P6) y la entrega. Solo lectura y sin dependencias de otros
 * Services.
 */
class AllocationBillingService
{
    /**
     * Facturado neto por porción (id de la línea del reparto → base sin IVA).
     *
     * @return Collection<int, string>
     */
    public function billedByLine(WorkOrderAllocation $allocation, bool $issuedOnly = false): Collection
    {
        return $this->billedForLines($allocation->lines()->pluck('id'), $issuedOnly);
    }

    /**
     * @param  Collection<int, int>  $lineIds  líneas de uno o de varios repartos
     * @return Collection<int, string>
     */
    private function billedForLines(Collection $lineIds, bool $issuedOnly): Collection
    {
        $statuses = $issuedOnly ? [InvoiceStatus::ISSUED] : InvoiceStatus::currentStatuses();
        $items = InvoiceItem::whereIn('allocation_line_id', $lineIds)
            ->whereHas('invoice', fn ($q) => $q->whereIn('status', $statuses))
            ->get();
        $credited = $this->creditedByInvoiceItem($items->pluck('id'));

        return $items->groupBy('allocation_line_id')->map(fn (Collection $lines) => $lines->reduce(
            fn (string $sum, InvoiceItem $item) => bcadd($sum, bcsub(Decimal::of($item->base_total, 2), $credited[$item->id] ?? '0.00', 2), 2),
            '0.00'
        ));
    }

    /**
     * Facturas vigentes de una versión con facturado neto (P6 con P10): el detalle de ALLOCATION_HAS_INVOICES.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pendingInvoices(WorkOrderAllocation $allocation): array
    {
        return Invoice::where('allocation_id', $allocation->id)
            ->whereIn('status', InvoiceStatus::currentStatuses())
            ->with(['items', 'payments', 'creditNotes', 'withholdings', 'creditApplications', 'generatedCredits'])
            ->orderBy('id')
            ->get()
            ->filter(function (Invoice $invoice) {
                // COB-08: la línea de descuento de un anticipo no es facturado del reparto.
                $items = $invoice->items->whereNull('advance_invoice_id');
                $credited = $this->creditedByInvoiceItem($items->pluck('id'));
                $net = $items->reduce(fn (string $sum, InvoiceItem $item) => bcadd($sum, bcsub(Decimal::of($item->base_total, 2), $credited[$item->id] ?? '0.00', 2), 2), '0.00');

                return bccomp($net, '0', 2) > 0;
            })
            ->map(fn (Invoice $invoice) => [
                'invoice_id' => $invoice->id,
                'number' => $invoice->number,
                'customer_name' => $invoice->customer_name,
                'status' => $invoice->status->value,
                'has_payments' => bccomp($invoice->paidTotal(), '0', 2) > 0,
                'credited_total' => $invoice->creditedTotal(),
            ])
            ->values()
            ->all();
    }

    /**
     * Modalidad neta del deducible (M10) en vigor para el siniestro: elegida en el siniestro y habilitada en la
     * configuración (insurer.deductible_net_mode). Apagada, rige la regla A aunque el siniestro la tenga cargada.
     */
    public function netMode(Claim $claim): bool
    {
        return config('insurer.deductible_net_mode') && $claim->deductible_billing_mode === DeductibleBillingMode::NET_OF_DEDUCTIBLE;
    }

    /**
     * El deducible del siniestro se factura (M10): modalidad neta en vigor y sabiendo si incluye el IVA. Sin eso, un
     * deducible mayor a 0 queda con el tratamiento fiscal pendiente (`deductible_fiscal_pending`).
     */
    public function deductibleInvoiced(Claim $claim): bool
    {
        return $this->netMode($claim) && $claim->deductible_includes_tax !== null;
    }

    /**
     * Un importe de deducible tal como se informa, sin IVA (V15: el siniestro dice si lo incluye). Null si el importe
     * es desconocido o no se indicó si incluye el IVA.
     */
    public function deductibleBase(Claim $claim, int|float|string|null $informed): ?string
    {
        if ($informed === null || $claim->deductible_includes_tax === null) {
            return null;
        }

        $amount = Decimal::of($informed, 2);

        if (! $claim->deductible_includes_tax) {
            return $amount;
        }

        $rate = (string) config('invoice.default_tax_rate', 10);

        return Decimal::round(bcdiv(bcmul($amount, '100', 6), bcadd('100', $rate, 6), 6), 2);
    }

    /**
     * Base del deducible asignado a la OT (M10), sin el tope de V16: con la modalidad neta, el deducible del reparto sin
     * IVA; sin ella, 0. Null si falta saber si el deducible incluye el IVA. La propuesta del reparto la descuenta de lo
     * cubierto hasta donde alcance.
     */
    public function ownerDeductibleBase(WorkOrderAllocation $allocation): ?string
    {
        $claim = $allocation->claim;

        if (! $this->netMode($claim) || $allocation->deductible_amount === null || bccomp((string) $allocation->deductible_amount, '0', 2) <= 0) {
            return '0.00';
        }

        return $this->deductibleBase($claim, $allocation->deductible_amount);
    }

    /**
     * Lo que deben sumar las porciones owner_deductible del reparto (R11): la base del deducible de la OT, como máximo
     * lo que la aseguradora cubre en ella (V16: lo cubierto más lo que ya pasó al deducible). Lo que sobra no se cobra.
     * Null si falta saber si el deducible incluye el IVA.
     *
     * @param  Collection<int, WorkOrderAllocationLine>|null  $lines  Las porciones a considerar; por defecto, las guardadas.
     */
    public function expectedOwnerDeductible(WorkOrderAllocation $allocation, ?Collection $lines = null): ?string
    {
        $base = $this->ownerDeductibleBase($allocation);

        if ($base === null || bccomp($base, '0', 2) <= 0) {
            return $base;
        }

        $coverable = $this->coverableByInsurer($lines ?? $allocation->lines()->get());

        return bccomp($base, $coverable, 2) <= 0 ? $base : $coverable;
    }

    /**
     * Parte de la base del deducible de la OT que no se cobra porque supera lo que cubre la aseguradora (V16). 0 sin
     * deducible, sin la modalidad neta o sin saber si incluye el IVA.
     *
     * @param  Collection<int, WorkOrderAllocationLine>|null  $lines
     */
    public function uncollectedDeductible(WorkOrderAllocation $allocation, ?Collection $lines = null): string
    {
        $base = $this->ownerDeductibleBase($allocation);
        $expected = $this->expectedOwnerDeductible($allocation, $lines);

        return $base === null || $expected === null ? '0.00' : bcsub($base, $expected, 2);
    }

    /**
     * Lo que la aseguradora cubriría en el reparto antes del deducible: sus porciones más las del deducible.
     *
     * @param  Collection<int, WorkOrderAllocationLine>  $lines
     */
    private function coverableByInsurer(Collection $lines): string
    {
        return $lines
            ->filter(fn (WorkOrderAllocationLine $line) => in_array($line->portion_type, [AllocationPortionType::INSURER_COVERED, AllocationPortionType::OWNER_DEDUCTIBLE], true))
            ->reduce(fn (string $sum, WorkOrderAllocationLine $line) => bcadd($sum, Decimal::of($line->amount, 2), 2), '0.00');
    }

    /**
     * Facturación del siniestro según el deducible: con el deducible informado e igual a 0 (A) o, mayor a 0, con la
     * modalidad neta (M10) y sabiendo si incluye el IVA.
     */
    public function ensureDeductibleAllowsInvoicing(Claim $claim): void
    {
        if ($claim->deductible_amount === null) {
            throw new ClaimException('El deducible del siniestro es desconocido: no se factura hasta informarlo.', 422, 'CLAIM_DEDUCTIBLE_UNKNOWN');
        }

        if (bccomp((string) $claim->deductible_amount, '0', 2) <= 0) {
            return;
        }

        if (! $this->netMode($claim)) {
            throw new AllocationException(
                'El siniestro tiene deducible: su facturación espera la definición de la modalidad del deducible.',
                422,
                'ALLOCATION_DEDUCTIBLE_MODE_UNDEFINED'
            );
        }

        if ($claim->deductible_includes_tax === null) {
            throw new ClaimException(
                'Indique en el siniestro si el deducible incluye el IVA: sin eso no se factura.',
                422,
                'CLAIM_DEDUCTIBLE_TAX_UNDEFINED'
            );
        }
    }

    /**
     * Antes de facturar un reparto: sus porciones del deducible siguen coincidiendo con el deducible y la modalidad del
     * siniestro (R11). Cambiaron después de confirmarlo → se genera otra versión.
     */
    public function ensureDeductibleAllocated(WorkOrderAllocation $allocation): void
    {
        $expected = $this->expectedOwnerDeductible($allocation);
        $allocated = $allocation->lines()->where('portion_type', AllocationPortionType::OWNER_DEDUCTIBLE)->get()
            ->reduce(fn (string $sum, WorkOrderAllocationLine $line) => bcadd($sum, (string) $line->amount, 2), '0.00');

        if ($expected === null || bccomp($allocated, $expected, 2) !== 0) {
            throw new AllocationException(
                'El deducible del reparto no coincide con el deducible o la modalidad actual del siniestro: genere una nueva versión del reparto.',
                422,
                'ALLOCATION_DEDUCTIBLE_MISMATCH'
            );
        }
    }

    /**
     * Antes de emitir una factura del reparto: la versión sigue confirmada, el deducible lo permite y ninguna porción
     * queda facturada por más de su importe (R8).
     */
    public function ensureIssuable(Invoice $invoice): void
    {
        $allocation = WorkOrderAllocation::whereKey($invoice->allocation_id)->lockForUpdate()->firstOrFail();

        if ($allocation->status !== AllocationStatus::CONFIRMED) {
            throw new AllocationException(
                'El reparto de esta factura fue sustituido por otra versión: elimine el borrador y facture desde el reparto vigente.',
                409,
                'ALLOCATION_SUPERSEDED'
            );
        }

        $this->ensureDeductibleAllowsInvoicing($allocation->claim);
        $this->ensureDeductibleAllocated($allocation);

        $billed = $this->billedByLine($allocation);
        $exceeded = $allocation->lines()->get()->contains(
            fn (WorkOrderAllocationLine $line) => bccomp($billed[$line->id] ?? '0.00', Decimal::of($line->amount, 2), 2) > 0
        );

        if ($exceeded) {
            throw new InvoiceException('Lo facturado supera alguna porción del reparto.', 409, 'INVOICE_EXCEEDS_ALLOCATION');
        }
    }

    /**
     * Para la entrega: el reparto está confirmado y todas sus porciones (salvo las del taller) facturadas y emitidas.
     */
    public function isFullyInvoiced(?WorkOrderAllocation $allocation): bool
    {
        if (! $allocation) {
            return false;
        }

        return $this->portionsInvoiced($allocation->lines()->get(), $this->billedByLine($allocation, issuedOnly: true));
    }

    /**
     * isFullyInvoiced() de varios repartos con una sola lectura (R-5), por id de reparto. Usa las líneas ya cargadas en cada
     * uno (`lines`): es para los reportes; un control antes de escribir usa isFullyInvoiced(), que siempre lee de la base.
     *
     * @param  Collection<int, WorkOrderAllocation>  $allocations
     * @return Collection<int, bool>
     */
    public function fullyInvoiced(Collection $allocations): Collection
    {
        $billed = $this->billedForLines($allocations->flatMap(fn (WorkOrderAllocation $allocation) => $allocation->lines->pluck('id')), issuedOnly: true);

        return $allocations->mapWithKeys(fn (WorkOrderAllocation $allocation) => [$allocation->id => $this->portionsInvoiced($allocation->lines, $billed)]);
    }

    /**
     * @param  Collection<int, WorkOrderAllocationLine>  $lines
     * @param  Collection<int, string>  $billed
     */
    private function portionsInvoiced(Collection $lines, Collection $billed): bool
    {
        return $lines
            ->reject(fn (WorkOrderAllocationLine $line) => $line->portion_type === AllocationPortionType::WORKSHOP_ABSORBED)
            ->every(fn (WorkOrderAllocationLine $line) => bccomp($billed[$line->id] ?? '0.00', Decimal::of($line->amount, 2), 2) >= 0);
    }

    /**
     * Para la entrega (A): el siniestro abierto de la recepción con deducible desconocido, o mayor a 0 sin la modalidad
     * neta (M10) o sin saber si incluye el IVA; null si no hay. Con la modalidad neta rigen las facturas.
     */
    public function claimWithPendingDeductible(int $receptionId): ?Claim
    {
        $claim = Claim::where('reception_id', $receptionId)->where('status', ClaimStatus::OPEN)->first();

        if (! $claim) {
            return null;
        }

        if ($claim->deductible_amount === null) {
            return $claim;
        }

        $positive = bccomp((string) $claim->deductible_amount, '0', 2) > 0;

        return $positive && (! $this->netMode($claim) || $claim->deductible_includes_tax === null) ? $claim : null;
    }

    /**
     * Base acreditada por línea de factura (notas de crédito vigentes).
     *
     * @return Collection<int, string>
     */
    private function creditedByInvoiceItem(Collection $invoiceItemIds): Collection
    {
        return InvoiceCreditNoteItem::whereIn('invoice_item_id', $invoiceItemIds)
            ->whereHas('creditNote', fn ($q) => $q->where('status', CreditNoteStatus::REGISTERED))
            ->get()
            ->groupBy('invoice_item_id')
            ->map(fn (Collection $items) => $items->reduce(fn (string $sum, $item) => bcadd($sum, (string) $item->base_amount, 2), '0.00'));
    }
}
