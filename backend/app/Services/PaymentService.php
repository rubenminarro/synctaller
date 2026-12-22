<?php

namespace App\Services;

use App\Enums\CancellationReasonCode;
use App\Enums\DocumentSeries;
use App\Enums\InvoiceCondition;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentSettlementStatus;
use App\Enums\PaymentStatus;
use App\Enums\SensitiveOperation;
use App\Exceptions\PaymentException;
use App\Models\CashSession;
use App\Models\Invoice;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Models\PaymentBatch;
use App\Models\PaymentSettlement;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Pagos contra facturas emitidas (FASE 16). Una factura admite varios pagos
 * (contado o crédito) hasta cubrir su total; los de crédito llevan recibo.
 * Cada pago queda en la sesión de caja que lo registró y, si se anula, en la de la anulación (COB-03, reglas 6.41).
 * Orden de bloqueo: factura → pago → sesión de caja → serie de recibos. La factura se bloquea con la primera consulta
 * de la transacción: en MySQL (REPEATABLE READ) una lectura común anterior fijaría la foto antes de esperar el bloqueo
 * y el saldo no vería los pagos confirmados entretanto (historial 2.171).
 */
class PaymentService
{
    public function __construct(
        protected DocumentSequenceService $documentSequences,
        protected OperationPolicyService $policies,
        protected CashSessionService $cashSessions
    ) {}

    /**
     * `$batch`: el lote de pago que registra el cobro (CON-03), con la factura ya bloqueada por el lote.
     */
    public function register(Invoice $invoice, array $data, User $user, ?PaymentBatch $batch = null): Payment
    {
        return DB::transaction(function () use ($invoice, $data, $user, $batch) {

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

            // COB-03: la sesión de caja, ya bloqueada, o null si queda fuera de caja (reglas 10 y 11).
            $session = $this->cashSessions->resolveFor(
                $user,
                isset($data['cash_session_id']) ? (int) $data['cash_session_id'] : null,
                $method === PaymentMethod::CASH
            );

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
                'cash_session_id' => $session?->id,
                'payment_batch_id' => $batch?->id,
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
     * solicitud ya aprobada que se ejecuta (`OperationApprovalService`), con la sesión de caja elegida al pedirla.
     * `$cashSessionId` elige la caja de la contrapartida cuando la sesión del pago ya cerró (regla 14).
     */
    public function cancel(
        Payment $payment,
        string $reason,
        User $user,
        ?CancellationReasonCode $reasonCode = null,
        ?OperationApproval $approved = null,
        ?int $cashSessionId = null
    ): Payment|OperationApproval {
        return DB::transaction(function () use ($payment, $reason, $user, $reasonCode, $approved, $cashSessionId) {

            $invoice = Invoice::whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== PaymentStatus::REGISTERED) {
                throw $this->notCancellable();
            }

            // COB-07, regla 14: lo cobrado de más ya pasó a un saldo a favor.
            ClientCreditService::ensureNoGeneratedCredit($invoice);

            // CON-03, regla 10: la transferencia se concilia completa; el cobro de un lote se anula con el lote.
            if ($payment->payment_batch_id !== null) {
                throw new PaymentException(
                    'El cobro es parte de un lote de pago: no se anula suelto. El administrador anula el lote entero y lo carga de nuevo.',
                    409,
                    'PAYMENT_IN_BATCH'
                );
            }

            // CON-02a, regla 3: el dinero ya figura acreditado (o espera la aprobación de su diferencia). Primero se anula
            // la acreditación; con la acreditación rechazada, anular el cobro es lo esperado.
            if (PaymentSettlement::where('payment_id', $payment->id)
                ->whereIn('status', [PaymentSettlementStatus::CONFIRMED, PaymentSettlementStatus::AWAITING_APPROVAL])
                ->exists()) {
                throw new PaymentException(
                    'El cobro figura acreditado en una cuenta del taller: primero el administrador anula la acreditación.',
                    409,
                    'PAYMENT_SETTLED'
                );
            }

            // COB-03, regla 14: la sesión de la anulación, ya bloqueada; la del registro no cambia nunca.
            $session = $approved !== null
                ? $this->cashSessions->forApproved($approved)
                : $this->cashSessions->forCancellation($payment->cash_session_id, $user, $cashSessionId, $payment->method === PaymentMethod::CASH);

            if ($approved === null
                && ($request = $this->policies->requestIfRequired(SensitiveOperation::PAYMENT_CANCEL, $payment, $reason, $reasonCode, $user, $session?->id))) {
                return $request;
            }

            $payment->update([
                'status' => PaymentStatus::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancellation_reason' => $reason,
                'cancellation_reason_code' => $reasonCode,
                'cancel_cash_session_id' => $session?->id,
            ]);

            return $payment->load('invoice');
        });
    }

    /**
     * Anula un cobro como parte de la anulación de su lote (CON-03, regla 9). El lote ya bloqueó la factura y el cobro,
     * comprobó la acreditación y la política, y resolvió la sesión de caja de la contrapartida.
     */
    public function cancelInBatch(Payment $payment, string $reason, User $user, ?CancellationReasonCode $reasonCode, ?CashSession $session): void
    {
        if ($payment->status !== PaymentStatus::REGISTERED) {
            throw $this->notCancellable();
        }

        $payment->update([
            'status' => PaymentStatus::CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by' => $user->id,
            'cancellation_reason' => $reason,
            'cancellation_reason_code' => $reasonCode,
            'cancel_cash_session_id' => $session?->id,
        ]);
    }

    private function notCancellable(): PaymentException
    {
        return new PaymentException('El pago ya está anulado.', 422, 'PAYMENT_NOT_CANCELLABLE');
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
