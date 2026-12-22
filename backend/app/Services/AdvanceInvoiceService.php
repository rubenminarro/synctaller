<?php

namespace App\Services;

use App\Enums\ClaimStatus;
use App\Enums\InvoiceCondition;
use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Enums\TaxRate;
use App\Enums\WorkOrderStatus;
use App\Exceptions\InvoiceException;
use App\Models\Claim;
use App\Models\Client;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\Decimal;
use App\Support\Format;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Facturas de anticipo de la OT y su descuento en la factura final (COB-08, reglas 6.54). Cobrar un anticipo hace nacer
 * el IVA (C1-D01): se documenta con una factura de una sola línea. La factura final va por la diferencia (C1-D02): lleva
 * una línea negativa por cada anticipo emitido de la misma OT y el mismo cliente. Orden de bloqueo: OT → facturas de
 * anticipo de la OT (por id) → factura final.
 */
class AdvanceInvoiceService
{
    public function __construct(protected OwnerShareService $ownerShare) {}

    /**
     * Genera una factura de anticipo en borrador (regla 17): OT no cancelada y sin factura final vigente para el cliente,
     * que es el dueño o, en un siniestro, un responsable de la OT. Importe con IVA incluido, una línea.
     *
     * @param  array{client_id: int, amount: int|string, tax_rate?: int|null, description?: string|null}  $data
     */
    public function create(WorkOrder $workOrder, array $data, User $user): Invoice
    {
        return DB::transaction(function () use ($workOrder, $data, $user) {
            $workOrder = WorkOrder::whereKey($workOrder->id)->lockForUpdate()->firstOrFail();

            if ($workOrder->status === WorkOrderStatus::CANCELLED) {
                throw $this->notAllowed('La orden de trabajo está cancelada: no admite anticipos.');
            }

            $clientId = (int) $data['client_id'];

            if (! in_array($clientId, $this->responsibleClientIds($workOrder), true)) {
                throw $this->notAllowed('El cliente no es responsable de esta orden de trabajo: el anticipo es del dueño o, en un siniestro, de quien tiene una parte a cargo.');
            }

            if ($this->finalInvoiceExists($workOrder, $clientId)) {
                throw $this->notAllowed('El cliente ya tiene la factura final de esta orden de trabajo: el anticipo se pide antes de facturarla.');
            }

            $client = Client::withTrashed()->findOrFail($clientId);
            $insurer = Insurer::where('client_id', $clientId)->first();
            $rate = TaxRate::from((int) ($data['tax_rate'] ?? config('invoice.default_tax_rate', 10)));
            $amount = Decimal::of($data['amount'], (int) config('invoice.decimals', 0));

            $invoice = Invoice::create([
                'work_order_id' => $workOrder->id,
                'kind' => InvoiceKind::ADVANCE,
                'client_id' => $client->id,
                'status' => InvoiceStatus::DRAFT,
                'customer_name' => $client->display_name,
                'customer_tax_id' => $client->document_number,
                'customer_address' => $client->address,
                'customer_phone' => $client->phone,
                'customer_email' => $client->email,
                'condition' => $insurer ? InvoiceCondition::CREDIT : InvoiceCondition::CASH,
                'due_date' => $insurer ? now()->addDays($insurer->payment_term_days ?? 30)->toDateString() : null,
                'created_by' => $user->id,
            ]);

            $base = self::baseFromGross($amount, $rate);
            $item = new InvoiceItem([
                'source_type' => $workOrder->getMorphClass(),
                'source_id' => $workOrder->id,
                'description' => mb_substr(filled($data['description'] ?? null) ? $data['description'] : "Anticipo {$workOrder->code}", 0, 255),
                'quantity' => '1',
                'base_unit_price' => $base,
                'base_total' => $base,
                'tax_rate' => $rate,
                'discount' => '0',
            ]);
            $item->recalculate();
            $invoice->items()->save($item);

            InvoiceService::recalculateTotals($invoice);

            return $invoice;
        });
    }

    /**
     * Líneas de descuento de los anticipos emitidos del cliente en la OT, para la factura final (reglas 19 y 20). Bloquea
     * los anticipos por id, después de la OT. Un anticipo en borrador frena la factura final (P-3), y los anticipos no
     * pueden superar lo que la factura final tiene a su misma tasa de IVA.
     *
     * @param  array<int, array<string, mixed>>  $finalLines  líneas de la factura final, con `tax_rate` y `total`
     * @return array<int, array<string, mixed>>
     */
    public function deductionLines(WorkOrder $workOrder, int $clientId, array $finalLines): array
    {
        // Se bloquean por clave primaria, no por el índice (work_order_id, kind, status): en MySQL ese rango quedaría
        // bloqueado y la anulación de un anticipo, que cambia su estado en ese índice, haría un deadlock. Los ids se
        // leen sin bloqueo porque un anticipo nuevo necesita el bloqueo de la OT, que ya se tiene; el estado se mira
        // después de bloquear, con su valor vigente.
        $ids = Invoice::advance()
            ->where('work_order_id', $workOrder->id)
            ->where('client_id', $clientId)
            ->orderBy('id')
            ->pluck('id');

        $advances = Invoice::whereKey($ids)->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (Invoice $advance) => in_array($advance->status, InvoiceStatus::currentStatuses(), true))
            ->values();

        $draft = $advances->firstWhere('status', InvoiceStatus::DRAFT);

        if ($draft !== null) {
            throw new InvoiceException(
                'El cliente tiene una factura de anticipo en borrador: emítala o elimínela antes de generar la factura final.',
                409,
                'ADVANCE_INVOICE_DRAFT'
            );
        }

        $lines = $advances->map(function (Invoice $advance) {
            $amount = $advance->advanceDeductibleAmount();

            if (bccomp($amount, '0', 2) <= 0) {
                return null;
            }

            $rate = $advance->items()->firstOrFail()->tax_rate;
            $base = bcmul(self::baseFromGross($amount, $rate), '-1', 2);
            $negative = bcmul($amount, '-1', 2);

            return [
                'source_type' => $advance->getMorphClass(),
                'source_id' => $advance->id,
                'advance_invoice_id' => $advance->id,
                'description' => "Anticipo, factura {$advance->number}",
                'quantity' => '1',
                'base_unit_price' => $base,
                'base_total' => $base,
                'tax_rate' => $rate,
                'unit_price' => $negative,
                'discount' => '0',
                'total' => $negative,
            ];
        })->filter()->values();

        $this->ensureWithinFinalInvoice($lines, $finalLines);

        return $lines->all();
    }

    /**
     * Regla 21: el anticipo descontado en una factura final vigente no se anula ni recibe notas de crédito. Con la factura
     * de anticipo ya bloqueada.
     */
    public static function ensureNotDeducted(Invoice $invoice): void
    {
        if (! $invoice->isAdvance()) {
            return;
        }

        $final = $invoice->deductingInvoice(lock: true);

        if ($final !== null) {
            throw new InvoiceException(
                'La factura de anticipo está descontada en la factura final '.($final->number ?? "en borrador #{$final->id}").': primero se anula o se elimina la factura final.',
                409,
                'ADVANCE_ALREADY_DEDUCTED'
            );
        }
    }

    /**
     * Precio sin IVA de un importe con IVA incluido, a 2 decimales: al recalcular, la línea vuelve a dar el importe.
     */
    public static function baseFromGross(string $gross, TaxRate $rate): string
    {
        return Decimal::round(bcdiv(bcmul(Decimal::of($gross, 2), '100', 8), bcadd('100', (string) $rate->value, 0), 8), 2);
    }

    /**
     * Clientes a los que la OT admite un anticipo: el dueño y, si es de un siniestro, la aseguradora y quien tenga una
     * porción en el reparto confirmado.
     *
     * @return array<int, int>
     */
    public function responsibleClientIds(WorkOrder $workOrder): array
    {
        $workOrder->loadMissing('reception');
        $ids = [(int) $workOrder->reception->client_id];

        if ($this->ownerShare->requiresAllocation($workOrder)) {
            $insurerClient = Claim::where('reception_id', $workOrder->reception_id)
                ->where('status', '!=', ClaimStatus::CANCELLED)
                ->with('insurer')
                ->first()?->insurer?->client_id;

            if ($insurerClient !== null) {
                $ids[] = (int) $insurerClient;
            }

            $allocation = $workOrder->confirmedAllocation()->first();

            if ($allocation !== null) {
                $ids = [...$ids, ...$allocation->lines()->distinct()->pluck('client_id')->map(fn ($id) => (int) $id)->all()];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Facturas de anticipo, con su estado de descuento y su antigüedad (regla 24).
     */
    public function listQuery(array $filters): Builder
    {
        return Invoice::advance()
            ->with(['workOrder', 'deductingItems.invoice'])
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['client_id'] ?? null, fn ($q, $id) => $q->where('client_id', $id))
            ->when($filters['work_order_id'] ?? null, fn ($q, $id) => $q->where('work_order_id', $id))
            ->when(($filters['deducted'] ?? null) !== null, function ($q) use ($filters) {
                $deducted = fn ($sub) => $sub->whereHas('invoice', fn ($i) => $i->whereIn('status', InvoiceStatus::currentStatuses()));

                return filter_var($filters['deducted'], FILTER_VALIDATE_BOOLEAN)
                    ? $q->whereHas('deductingItems', $deducted)
                    : $q->whereDoesntHave('deductingItems', $deducted);
            })
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($w) => $w
                ->where('number', 'like', "%{$search}%")
                ->orWhere('customer_name', 'like', "%{$search}%")
                ->orWhere('customer_tax_id', 'like', "%{$search}%")
                ->orWhereHas('workOrder', fn ($o) => $o->where('code', 'like', "%{$search}%"))))
            ->orderByDesc('id');
    }

    private function finalInvoiceExists(WorkOrder $workOrder, int $clientId): bool
    {
        return Invoice::standard()
            ->where('work_order_id', $workOrder->id)
            ->where('client_id', $clientId)
            ->whereIn('status', InvoiceStatus::currentStatuses())
            ->exists();
    }

    /**
     * Regla 20: los anticipos no superan la factura final, comparados por tasa de IVA (una base imponible negativa no es
     * un documento válido).
     *
     * @param  Collection<int, array<string, mixed>>  $deductions
     * @param  array<int, array<string, mixed>>  $finalLines
     */
    private function ensureWithinFinalInvoice(Collection $deductions, array $finalLines): void
    {
        $byRate = fn (iterable $lines) => collect($lines)->groupBy(fn (array $line) => ($line['tax_rate'] instanceof TaxRate ? $line['tax_rate'] : TaxRate::from((int) $line['tax_rate']))->value)
            ->map(fn (Collection $rows) => $rows->reduce(fn (string $sum, array $line) => bcadd($sum, Decimal::of($line['total'], 2), 2), '0.00'));

        $final = $byRate($finalLines);

        foreach ($byRate($deductions) as $rate => $deducted) {
            $available = $final[$rate] ?? '0.00';
            $excess = bcadd($available, $deducted, 2);

            if (bccomp($excess, '0', 2) < 0) {
                $label = TaxRate::from((int) $rate)->label();

                throw new InvoiceException(
                    'Los anticipos superan la factura final en '.Format::money(bcmul($excess, '-1', 2))." ({$label}): registre primero una nota de crédito sobre la factura de anticipo por lo que sobra.",
                    422,
                    'ADVANCE_EXCEEDS_INVOICE'
                );
            }
        }
    }

    private function notAllowed(string $message): InvoiceException
    {
        return new InvoiceException($message, 422, 'ADVANCE_INVOICE_NOT_ALLOWED');
    }
}
