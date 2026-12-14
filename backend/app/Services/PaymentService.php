<?php

namespace App\Services;

use App\Enums\CancellationReasonCode;
use App\Enums\DocumentSeries;
use App\Enums\InvoiceCondition;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SensitiveOperation;
use App\Exceptions\PaymentException;
use App\Models\Invoice;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Pagos contra facturas emitidas (FASE 16). Una factura admite varios pagos
 * (contado o crédito) hasta cubrir su total; los de crédito llevan recibo.
 * Orden de bloqueo: factura → pago → serie de recibos.
 */
class PaymentService
{
    public function __construct(
        protected DocumentSequenceService $documentSequences,
        protected OperationPolicyService $policies
    ) {}

    public function register(Invoice $invoice, array $data, User $user): Payment
    {
        return DB::transaction(function () use ($invoice, $data, $user) {

            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($invoice->status !== InvoiceStatus::ISSUED) {
                throw new PaymentException(
                    "La factura {$invoice->status->label()} no admite pagos; solo las emitidas.",
                    422,
                    'INVOICE_NOT_PAYABLE'
                );
            }

            $balance = $invoice->balance();

            if (bccomp($balance, '0', 2) <= 0) {
                throw new PaymentException(
                    'La factura ya está pagada.',
                    422,
                    'INVOICE_ALREADY_PAID'
                );
            }

            $amount = bcadd((string) $data['amount'], '0', 2);

            if (bccomp($amount, $balance, 2) > 0) {
                throw new PaymentException(
                    "El pago ({$amount}) supera el saldo de la factura ({$balance}).",
                    422,
                    'PAYMENT_EXCEEDS_BALANCE'
                );
            }

            $paymentDate = isset($data['payment_date']) ? Carbon::parse($data['payment_date']) : now();

            if ($paymentDate->copy()->startOfDay()->lt($invoice->issue_date)) {
                throw new PaymentException(
                    "La fecha del pago no puede ser anterior a la emisión de la factura ({$invoice->issue_date->toDateString()}).",
                    422,
                    'PAYMENT_DATE_BEFORE_ISSUE'
                );
            }

            $method = PaymentMethod::from($data['method']);

            $attributes = [
                ...$this->cashChange($method, $amount, $data['amount_received'] ?? null),
                'payment_date' => $paymentDate->toDateString(),
                'amount' => $amount,
                'method' => $method,
                'reference' => $method === PaymentMethod::CASH ? null : ($data['reference'] ?? null),
                'bank' => in_array($method, [PaymentMethod::TRANSFER, PaymentMethod::CHECK], true) ? ($data['bank'] ?? null) : null,
                'notes' => $data['notes'] ?? null,
                'status' => PaymentStatus::REGISTERED,
                'created_by' => $user->id,
            ];

            // Recibo correlativo (REC-000001) solo para facturas a crédito, con la serie RECEIPT (INT-03): la serie se
            // bloquea al final, admite huecos y no reutiliza números; un número repetido responde 409, nunca 500.
            $payment = $invoice->condition === InvoiceCondition::CREDIT
                ? $this->documentSequences->create(
                    DocumentSeries::RECEIPT,
                    fn (string $number) => $invoice->payments()->create([...$attributes, ...$this->receipt($number)])
                )
                : $invoice->payments()->create($attributes);

            return $payment->load('invoice');
        });
    }

    /**
     * Anula el pago o, si la política lo pide (SEG-04), deja la solicitud pendiente y la devuelve. `$approved` es la
     * solicitud ya aprobada que se ejecuta (`OperationApprovalService`).
     */
    public function cancel(
        Payment $payment,
        string $reason,
        User $user,
        ?CancellationReasonCode $reasonCode = null,
        ?OperationApproval $approved = null
    ): Payment|OperationApproval {
        return DB::transaction(function () use ($payment, $reason, $user, $reasonCode, $approved) {

            Invoice::whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== PaymentStatus::REGISTERED) {
                throw new PaymentException(
                    'El pago ya está anulado.',
                    422,
                    'PAYMENT_NOT_CANCELLABLE'
                );
            }

            if ($approved === null
                && ($request = $this->policies->requestIfRequired(SensitiveOperation::PAYMENT_CANCEL, $payment, $reason, $reasonCode, $user))) {
                return $request;
            }

            $payment->update([
                'status' => PaymentStatus::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancellation_reason' => $reason,
                'cancellation_reason_code' => $reasonCode,
            ]);

            return $payment->load('invoice');
        });
    }

    /**
     * Resumen de caja: pagos vigentes por medio de pago en el período.
     */
    public function summary(CarbonInterface $from, CarbonInterface $to): array
    {
        $inPeriod = fn ($query) => $query
            ->whereDate('payment_date', '>=', $from->toDateString())
            ->whereDate('payment_date', '<=', $to->toDateString());

        $rows = Payment::query()
            ->registered()
            ->tap($inPeriod)
            ->selectRaw('method, COUNT(*) as payments_count, SUM(amount) as total')
            ->groupBy('method')
            ->get()
            ->keyBy(fn ($row) => $row->getRawOriginal('method'));

        $byMethod = [];
        $total = '0.00';
        $count = 0;

        foreach (PaymentMethod::cases() as $method) {
            $row = $rows->get($method->value);
            $amount = bcadd((string) ($row?->total ?? '0'), '0', 2);

            $byMethod[] = [
                'method' => $method->value,
                'label' => $method->label(),
                'payments_count' => (int) ($row?->payments_count ?? 0),
                'total' => $amount,
            ];

            $total = bcadd($total, $amount, 2);
            $count += (int) ($row?->payments_count ?? 0);
        }

        // Efectivo: recibido (o el monto exacto si no se informó) y vuelto entregado.
        $cash = Payment::query()
            ->registered()
            ->where('method', PaymentMethod::CASH)
            ->tap($inPeriod)
            ->selectRaw('SUM(COALESCE(amount_received, amount)) as received, SUM(COALESCE(change_amount, 0)) as change_total')
            ->first();

        return [
            'period' => ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()],
            'payments_count' => $count,
            'total' => $total,
            'by_method' => $byMethod,
            'cash' => [
                'received' => bcadd((string) ($cash?->received ?? '0'), '0', 2),
                'change' => bcadd((string) ($cash?->change_total ?? '0'), '0', 2),
            ],
            'cancelled_count' => Payment::query()
                ->where('status', PaymentStatus::CANCELLED)
                ->tap($inPeriod)
                ->count(),
        ];
    }

    /**
     * En efectivo: lo entregado por el cliente y el vuelto. Sin monto entregado
     * se asume el exacto (sin vuelto). El Request ya exige entregado ≥ monto.
     */
    private function cashChange(PaymentMethod $method, string $amount, int|string|null $received): array
    {
        if ($method !== PaymentMethod::CASH || $received === null) {
            return [];
        }

        $received = bcadd((string) $received, '0', 2);

        return [
            'amount_received' => $received,
            'change_amount' => bcsub($received, $amount, 2),
        ];
    }

    /**
     * Número y correlativo del recibo a partir del código de la serie (REC-000007 → 7).
     */
    private function receipt(string $number): array
    {
        return [
            'receipt_sequence' => (int) substr($number, strlen(DocumentSeries::RECEIPT->prefix())),
            'receipt_number' => $number,
        ];
    }
}
