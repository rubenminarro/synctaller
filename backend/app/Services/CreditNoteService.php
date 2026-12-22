<?php

namespace App\Services;

use App\Enums\AllocationStatus;
use App\Enums\CancellationReasonCode;
use App\Enums\CreditNoteStatus;
use App\Enums\InvoiceStatus;
use App\Enums\SensitiveOperation;
use App\Enums\TaxRate;
use App\Exceptions\InvoiceException;
use App\Models\ClientCredit;
use App\Models\Invoice;
use App\Models\InvoiceCreditNote;
use App\Models\InvoiceCreditNoteItem;
use App\Models\InvoiceItem;
use App\Models\OperationApproval;
use App\Models\User;
use App\Models\WorkOrderAllocation;
use App\Support\Decimal;
use App\Support\Format;
use App\Support\IssuerSnapshot;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Notas de crédito emitidas fuera del sistema y registradas sobre una factura
 * emitida (P10). Por línea y parcial: ninguna línea se acredita por más de lo que
 * le queda. Bajan el saldo; si la nota supera el saldo de una factura cobrada, la
 * diferencia nace como saldo a favor del cliente, sin anular el pago (COB-09,
 * C2-D01). Un registro mal cargado se anula con motivo, salvo si el reparto de la
 * factura ya fue sustituido (INT-01) o si su saldo a favor ya tiene uso (COB-07,
 * regla 13). El número es único por timbrado entre las vigentes (INT-04).
 * Orden de bloqueo: factura → nota de crédito → reparto → saldo a favor.
 */
class CreditNoteService
{
    /** Lo que muestra el Resource de la nota. */
    public const RELATIONS = ['items', 'registrar', 'verifier', 'canceller', 'documents.uploader', 'clientCredit'];

    public function __construct(
        protected OperationPolicyService $policies,
        protected ClientCreditService $clientCredits
    ) {}

    /**
     * @param  array{number: string, stamp_number: string, issue_date: string, reason: string, reason_code: string, items: array<int, array{invoice_item_id: int, amount: int|string}>}  $data
     */
    public function register(Invoice $invoice, array $data, User $user): InvoiceCreditNote
    {
        return DB::transaction(function () use ($invoice, $data, $user) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($invoice->status !== InvoiceStatus::ISSUED) {
                throw new InvoiceException('Solo se registra una nota de crédito sobre una factura emitida.', 422, 'INVOICE_NOT_CREDITABLE');
            }

            if ($data['issue_date'] < $invoice->issue_date->toDateString()) {
                throw new InvoiceException('La nota de crédito no puede ser anterior a la emisión de la factura.', 422, 'CREDIT_NOTE_DATE_BEFORE_INVOICE');
            }

            // COB-08 (regla 21): el anticipo descontado en una factura final vigente no recibe notas de crédito.
            AdvanceInvoiceService::ensureNotDeducted($invoice);

            // INT-04: único por timbrado entre las vigentes. Una nota anterior a V18 sin timbrado bloquea su número para
            // cualquier timbrado (no se sabe cuál tenía).
            $duplicate = InvoiceCreditNote::registered()
                ->where('number', $data['number'])
                ->where(fn ($q) => $q->where('stamp_number', $data['stamp_number'])->orWhereNull('stamp_number'))
                ->exists();

            if ($duplicate) {
                throw $this->duplicateNumber($data);
            }

            $lines = $this->lines($invoice, $data['items']);
            $total = $lines->reduce(fn (string $sum, array $line) => bcadd($sum, $line['amount'], 2), '0.00');
            // COB-09 (regla 2): lo que la nota supera del saldo es dinero ya cobrado que pasa a saldo a favor.
            $balance = $invoice->balance();
            $excess = bccomp($total, $balance, 2) > 0 ? bcsub($total, bccomp($balance, '0', 2) > 0 ? $balance : '0.00', 2) : null;

            // El control de arriba bloquea solo esta factura: dos registros simultáneos sobre facturas distintas los
            // frena el índice único (stamp_number, number, registered_key), con el mismo 409 y nunca un 500.
            try {
                $creditNote = InvoiceCreditNote::create([
                    'invoice_id' => $invoice->id,
                    'number' => $data['number'],
                    'stamp_number' => $data['stamp_number'],
                    'issue_date' => $data['issue_date'],
                    'reason' => $data['reason'],
                    'reason_code' => $data['reason_code'],
                    // FAC-01: RUC y razón social del taller al registrarla (N-2.5).
                    'issuer_snapshot' => IssuerSnapshot::forCreditNote(),
                    'status' => CreditNoteStatus::REGISTERED,
                    'registered_by' => $user->id,
                    ...$this->totals($lines, $total),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                if (str_contains($e->getMessage(), 'registered_key')) {
                    throw $this->duplicateNumber($data);
                }

                throw $e;
            }

            $lines->each(fn (array $line) => $creditNote->items()->create($line));

            if ($excess !== null) {
                $this->clientCredits->createFromCreditNote($invoice, $creditNote, $excess, $user);
            }

            return $this->load($creditNote);
        });
    }

    /**
     * Anula la nota o, si la política lo pide (SEG-04), deja la solicitud pendiente y la devuelve. `$approved` es la
     * solicitud ya aprobada que se ejecuta (`OperationApprovalService`).
     */
    public function cancel(
        InvoiceCreditNote $creditNote,
        string $reason,
        User $user,
        ?CancellationReasonCode $reasonCode = null,
        ?OperationApproval $approved = null
    ): InvoiceCreditNote|OperationApproval {
        return DB::transaction(function () use ($creditNote, $reason, $user, $reasonCode, $approved) {
            $invoice = Invoice::whereKey($creditNote->invoice_id)->lockForUpdate()->first();
            $creditNote = InvoiceCreditNote::whereKey($creditNote->id)->lockForUpdate()->firstOrFail();

            if ($creditNote->status !== CreditNoteStatus::REGISTERED) {
                throw new InvoiceException('La nota de crédito ya está anulada.', 422, 'CREDIT_NOTE_NOT_CANCELLABLE');
            }

            // COB-08 (regla 21): anularla cambiaría lo que la factura final ya descontó del anticipo.
            if ($invoice !== null) {
                AdvanceInvoiceService::ensureNotDeducted($invoice);
            }

            // INT-01: anularla devolvería facturado neto a una versión sustituida del reparto, y la porción quedaría
            // facturada dos veces. El reparto se bloquea como al confirmar otra versión (factura → reparto).
            if ($invoice?->allocation_id !== null) {
                $allocation = WorkOrderAllocation::whereKey($invoice->allocation_id)->lockForUpdate()->first();

                if ($allocation?->status === AllocationStatus::SUPERSEDED) {
                    throw new InvoiceException(
                        'El reparto de esta factura fue sustituido por otra versión: la nota de crédito no se anula.',
                        409,
                        'CREDIT_NOTE_ALLOCATION_SUPERSEDED'
                    );
                }
            }

            // COB-07, regla 13: el saldo a favor que nació de la nota se anula con ella, si no tiene uso.
            $credit = $this->clientCredits->lockForOriginCancellation(
                ClientCredit::where('invoice_credit_note_id', $creditNote->id)->first(),
                'CREDIT_NOTE_CREDIT_USED',
                "La nota de crédito {$creditNote->number}"
            );

            // Regla 14: sin saldo a favor propio, anularla volvería a subir el saldo de una factura que ya pasó lo cobrado
            // de más a un saldo a favor (el de otra nota).
            if ($credit === null && $invoice !== null) {
                ClientCreditService::ensureNoGeneratedCredit($invoice);
            }

            if ($approved === null
                && ($request = $this->policies->requestIfRequired(SensitiveOperation::CREDIT_NOTE_CANCEL, $creditNote, $reason, $reasonCode, $user))) {
                return $request;
            }

            $this->clientCredits->cancelWithOrigin($credit, $reason, $user, $reasonCode);

            $creditNote->update([
                'status' => CreditNoteStatus::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancellation_reason' => $reason,
                'cancellation_reason_code' => $reasonCode,
            ]);

            return $this->load($creditNote);
        });
    }

    /**
     * Verificación (FAC-03): alguien comparó la nota registrada con el documento emitido. Solo una nota vigente y sin
     * verificar, con al menos un adjunto vigente. Bloquea la nota, como los adjuntos: una baja simultánea no deja
     * una nota verificada sin adjuntos.
     */
    public function verify(InvoiceCreditNote $creditNote, User $user): InvoiceCreditNote
    {
        return DB::transaction(function () use ($creditNote, $user) {
            $creditNote = InvoiceCreditNote::whereKey($creditNote->id)->lockForUpdate()->firstOrFail();

            if ($creditNote->status !== CreditNoteStatus::REGISTERED || $creditNote->verified_at !== null) {
                throw new InvoiceException(
                    $creditNote->verified_at !== null ? 'La nota de crédito ya está verificada.' : 'Una nota de crédito anulada no se verifica.',
                    422,
                    'CREDIT_NOTE_NOT_VERIFIABLE'
                );
            }

            if (! $creditNote->documents()->exists()) {
                throw new InvoiceException(
                    'Adjunte el documento de la nota de crédito antes de verificarla.',
                    422,
                    'CREDIT_NOTE_DOCUMENT_REQUIRED'
                );
            }

            $creditNote->update(['verified_by' => $user->id, 'verified_at' => now()]);

            return $this->load($creditNote);
        });
    }

    /**
     * @param  array{number: string, stamp_number: string}  $data
     */
    private function duplicateNumber(array $data): InvoiceException
    {
        return new InvoiceException(
            "Ya hay una nota de crédito vigente con el número {$data['number']} y el timbrado {$data['stamp_number']}.",
            409,
            'CREDIT_NOTE_DUPLICATE_NUMBER'
        );
    }

    public function load(InvoiceCreditNote $creditNote): InvoiceCreditNote
    {
        return $creditNote->load(self::RELATIONS);
    }

    /**
     * Lo acreditado de cada línea de la factura por las notas vigentes: [importe con IVA, base sin IVA].
     *
     * @return Collection<int, array{0: string, 1: string}>
     */
    public function creditedByItem(Invoice $invoice): Collection
    {
        return InvoiceCreditNoteItem::query()
            ->whereHas('creditNote', fn ($q) => $q->where('invoice_id', $invoice->id)->where('status', CreditNoteStatus::REGISTERED))
            ->get()
            ->groupBy('invoice_item_id')
            ->map(fn (Collection $items) => [
                $items->reduce(fn (string $sum, $item) => bcadd($sum, (string) $item->amount, 2), '0.00'),
                $items->reduce(fn (string $sum, $item) => bcadd($sum, (string) $item->base_amount, 2), '0.00'),
            ]);
    }

    /**
     * Una línea por línea de la factura acreditada. La base es proporcional a la línea (respeta su descuento); si se
     * acredita todo lo que le queda, es exactamente la base que le queda.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function lines(Invoice $invoice, array $input): Collection
    {
        $items = $invoice->items()->get()->keyBy('id');
        $credited = $this->creditedByItem($invoice);

        return collect($input)->map(function (array $line) use ($items, $credited) {
            /** @var InvoiceItem|null $item */
            $item = $items[$line['invoice_item_id']] ?? null;

            if (! $item) {
                throw new InvoiceException('Alguna línea no es de esta factura.', 422, 'CREDIT_NOTE_ITEM_MISMATCH');
            }

            [$creditedAmount, $creditedBase] = $credited[$item->id] ?? ['0.00', '0.00'];
            $amount = Decimal::of($line['amount'], 2);
            $remaining = bcsub(Decimal::of($item->total, 2), $creditedAmount, 2);

            if (bccomp($amount, $remaining, 2) > 0) {
                throw new InvoiceException(
                    "Lo acreditado de «{$item->description}» supera lo que le queda a la línea (".Format::money($remaining).').',
                    422,
                    'CREDIT_NOTE_EXCEEDS_LINE'
                );
            }

            $base = bccomp($amount, $remaining, 2) === 0
                ? bcsub(Decimal::of($item->base_total, 2), $creditedBase, 2)
                : Decimal::round(bcdiv(bcmul($amount, (string) $item->base_total, 8), (string) $item->total, 8), 2);

            return [
                'invoice_item_id' => $item->id,
                'description' => $item->description,
                'tax_rate' => $item->tax_rate,
                'amount' => $amount,
                'base_amount' => $base,
            ];
        })->values();
    }

    /**
     * Totales por tasa y liquidación del IVA, como en la factura.
     */
    private function totals(Collection $lines, string $total): array
    {
        $decimals = (int) config('invoice.decimals', 0);
        $byRate = fn (TaxRate $rate) => $lines->filter(fn (array $line) => $line['tax_rate'] === $rate)
            ->reduce(fn (string $sum, array $line) => bcadd($sum, $line['amount'], 2), '0.00');
        $iva = fn (TaxRate $rate) => Decimal::round(bcdiv($byRate($rate), $rate->liquidationDivisor(), 8), $decimals);

        return [
            'total' => $total,
            'total_exempt' => $byRate(TaxRate::EXEMPT),
            'total_5' => $byRate(TaxRate::FIVE),
            'total_10' => $byRate(TaxRate::TEN),
            'iva_5' => $iva(TaxRate::FIVE),
            'iva_10' => $iva(TaxRate::TEN),
        ];
    }
}
