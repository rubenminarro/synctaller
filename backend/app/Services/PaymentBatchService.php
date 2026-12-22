<?php

namespace App\Services;

use App\Enums\CancellationReasonCode;
use App\Enums\DocumentSeries;
use App\Enums\InvoiceCondition;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentBatchStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentSettlementStatus;
use App\Enums\PaymentStatus;
use App\Enums\SensitiveOperation;
use App\Enums\WithholdingTax;
use App\Exceptions\AppException;
use App\Exceptions\InvoiceException;
use App\Exceptions\PaymentException;
use App\Models\ClientCredit;
use App\Models\Invoice;
use App\Models\InvoiceWithholding;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Models\PaymentBatch;
use App\Models\PaymentBatchSettlement;
use App\Models\User;
use App\Support\Decimal;
use App\Support\Format;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lotes de pago (CON-03, reglas de negocio 6.50, docs/diseno-con-03.md): una transferencia o un cheque de un pagador
 * que paga dos o más de sus facturas, con las retenciones que la acompañan. Cada línea crea un cobro común
 * (`PaymentService`) y cada retención, una retención común (`InvoiceWithholdingService`), con sus reglas y sus
 * `error_code` de siempre. La transferencia se imputa entera a las facturas o, si se marca, lo que sobra o no se sabe
 * imputar queda como saldo a favor del pagador (COB-07, regla 4; C4-D05).
 *
 * Orden de bloqueo: facturas del lote por id → serie de lotes → cobros → sesión de caja → serie de recibos. La serie de
 * lotes va antes de los cobros porque el cobro es inmutable y nace con su lote (`payment_batch_id`); solo la usan los
 * lotes, que ya se ordenan por sus facturas, así que no cierra ningún ciclo con los cobros sueltos (historial 2.196).
 * El saldo a favor del remanente nace al final, con su serie. La anulación: facturas → cobros → lote → saldo a favor →
 * retenciones → sesión de caja, el orden de la anulación del cobro.
 */
class PaymentBatchService
{
    public function __construct(
        protected DocumentSequenceService $documentSequences,
        protected PaymentService $payments,
        protected InvoiceWithholdingService $withholdings,
        protected OperationPolicyService $policies,
        protected CashSessionService $cashSessions,
        protected ClientCreditService $clientCredits
    ) {}

    /**
     * Vista previa sin guardar (regla 6, P-5): por factura, saldo, cobro, retenciones y saldo después, y el total
     * imputado contra la transferencia. Las mismas comprobaciones que el registro, sin bloqueos; la diferencia con la
     * transferencia no es un error acá: se muestra.
     *
     * @return array<string, mixed>
     */
    public function preview(array $data): array
    {
        return $this->summary($data, $this->invoices($data, lock: false));
    }

    /**
     * Registra el lote (reglas 1 a 8): todo o nada.
     */
    public function register(array $data, User $user): PaymentBatch
    {
        return DB::transaction(function () use ($data, $user) {
            $invoices = $this->invoices($data, lock: true);
            $summary = $this->summary($data, $invoices);

            if (bccomp((string) $summary['difference_amount'], (string) $summary['credit_remainder_amount'], 2) !== 0) {
                throw $this->amountMismatch($summary);
            }

            $method = PaymentMethod::from($data['method']);
            $bank = $method === PaymentMethod::CHECK || $method === PaymentMethod::TRANSFER ? ($data['bank'] ?? null) : null;

            $batch = $this->documentSequences->create(DocumentSeries::PAYMENT_BATCH, fn (string $code) => PaymentBatch::create([
                'code' => $code,
                'client_id' => (int) $data['client_id'],
                'method' => $method,
                'batch_date' => $data['batch_date'],
                'reference' => trim((string) $data['reference']),
                'bank' => $bank,
                'transfer_amount' => $summary['transfer_amount'],
                'credit_remainder_amount' => $summary['credit_remainder_amount'],
                'notes' => $data['notes'] ?? null,
                'status' => PaymentBatchStatus::REGISTERED,
                'created_by' => $user->id,
            ]));

            foreach (array_values($data['payments'] ?? []) as $index => $line) {
                $invoice = $invoices->get((int) $line['invoice_id']);

                $this->forLine("payments.{$index}.amount", fn () => $this->payments->register($invoice, [
                    'amount' => $line['amount'],
                    'method' => $method->value,
                    'payment_date' => $data['batch_date'],
                    'reference' => $batch->reference,
                    'bank' => $bank,
                    'cash_session_id' => $data['cash_session_id'] ?? null,
                ], $user, $batch));
            }

            foreach (array_values($data['withholdings'] ?? []) as $index => $line) {
                $invoice = $invoices->get((int) $line['invoice_id']);

                $this->forLine("withholdings.{$index}.amount", fn () => $this->withholdings->register($invoice, [
                    'tax' => $line['tax'],
                    'amount' => $line['amount'],
                    'certificate_number' => $line['certificate_number'],
                    'certificate_stamp_number' => $line['certificate_stamp_number'],
                    'withholding_date' => $line['withholding_date'],
                ], $user, $batch));
            }

            if (bccomp($summary['credit_remainder_amount'], '0', 2) > 0) {
                $this->clientCredits->createFromBatch($batch, $summary['credit_remainder_amount'], $user);
            }

            return $this->load($batch);
        });
    }

    /**
     * Anula el lote entero, con todos sus cobros y retenciones (regla 9), o, si la política lo pide (SEG-04), deja la
     * solicitud pendiente y la devuelve. `$approved` es la solicitud ya aprobada que se ejecuta, con la sesión de caja
     * elegida al pedirla. `$cashSessionId` elige la caja de la contrapartida cuando la sesión de los cobros ya cerró
     * (COB-03, regla 14).
     */
    public function cancel(
        PaymentBatch $batch,
        string $reason,
        User $user,
        ?CancellationReasonCode $reasonCode = null,
        ?OperationApproval $approved = null,
        ?int $cashSessionId = null
    ): PaymentBatch|OperationApproval {
        return DB::transaction(function () use ($batch, $reason, $user, $reasonCode, $approved, $cashSessionId) {
            [$batch, $payments, $withholdings, $invoices] = $this->lockWithDocuments($batch);

            if ($batch->status !== PaymentBatchStatus::REGISTERED) {
                throw new PaymentException('El lote ya está anulado.', 422, 'PAYMENT_BATCH_NOT_CANCELLABLE');
            }

            // Como el cobro suelto (CON-02, regla 3): con el dinero acreditado, primero se anula la acreditación.
            $settled = PaymentBatchSettlement::where('payment_batch_id', $batch->id)
                ->whereIn('status', [PaymentSettlementStatus::CONFIRMED, PaymentSettlementStatus::AWAITING_APPROVAL])
                ->exists();

            if ($settled) {
                throw new PaymentException(
                    'La transferencia del lote figura acreditada en una cuenta del taller: primero el administrador anula la acreditación del lote.',
                    409,
                    'PAYMENT_BATCH_SETTLED'
                );
            }

            // COB-07, regla 13: el saldo a favor del remanente se anula con el lote, si no tiene uso; y ningún cobro se anula
            // en una factura que ya pasó lo cobrado de más a un saldo a favor (regla 14).
            $credit = $this->clientCredits->lockForOriginCancellation(
                ClientCredit::where('payment_batch_id', $batch->id)->first(),
                'PAYMENT_BATCH_CREDIT_USED',
                "El lote {$batch->code}"
            );
            $invoices->each(fn (Invoice $invoice) => ClientCreditService::ensureNoGeneratedCredit($invoice));

            // Todos los cobros del lote se registraron juntos, en la misma sesión de caja (o fuera de caja).
            $session = $approved !== null
                ? $this->cashSessions->forApproved($approved)
                : $this->cashSessions->forCancellation($payments->first()?->cash_session_id, $user, $cashSessionId, false);

            if ($approved === null
                && ($request = $this->policies->requestIfRequired(SensitiveOperation::PAYMENT_BATCH_CANCEL, $batch, $reason, $reasonCode, $user, $session?->id))) {
                return $request;
            }

            $payments->each(fn (Payment $payment) => $this->payments->cancelInBatch($payment, $reason, $user, $reasonCode, $session));
            $withholdings->each(fn (InvoiceWithholding $withholding) => $this->withholdings->cancelInBatch($withholding, $reason, $user, $reasonCode));
            $this->clientCredits->cancelWithOrigin($credit, $reason, $user, $reasonCode);

            $batch->update([
                'status' => PaymentBatchStatus::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancellation_reason' => $reason,
                'cancellation_reason_code' => $reasonCode,
            ]);

            return $this->load($batch);
        });
    }

    public function load(PaymentBatch $batch): PaymentBatch
    {
        return $batch->load([
            'client',
            'payments' => fn ($query) => $query->orderBy('id'),
            'payments.invoice',
            'payments.cashSession.register',
            'payments.cancelCashSession.register',
            'withholdings' => fn ($query) => $query->orderBy('id'),
            'withholdings.invoice',
            'settlement.bankAccount',
            'settlement.creator',
            'settlement.pendingApproval.requester',
            'settlement.reconciliationItem.reconciliation.bankAccount',
            'creator',
            'canceller',
            'pendingApproval.requester',
            'clientCredit',
        ]);
    }

    /**
     * Las facturas del lote, por id. Con `lock`, bloqueadas en orden de id (regla 7).
     *
     * @return Collection<int, Invoice>
     */
    private function invoices(array $data, bool $lock): Collection
    {
        $ids = collect($data['payments'] ?? [])->map(fn (array $line) => (int) $line['invoice_id'])->unique()->sort()->values();

        return Invoice::whereKey($ids)
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get()
            ->keyBy('id');
    }

    /**
     * Comprueba cada línea (reglas 1 a 5) y calcula la imputación. La primera línea con error responde con su
     * `error_code` y la línea en `errors`.
     *
     * @param  Collection<int, Invoice>  $invoices
     * @return array{transfer_amount: string|null, payments_total: string, withholdings_total: string, difference_amount: string|null, credit_remainder_amount: string, invoices: list<array<string, mixed>>}
     */
    private function summary(array $data, Collection $invoices): array
    {
        $clientId = (int) $data['client_id'];
        $batchDate = $data['batch_date'] ?? null;
        $paid = [];
        $withheld = [];

        foreach (array_values($data['payments'] ?? []) as $index => $line) {
            $invoice = $invoices->get((int) $line['invoice_id']);
            $key = "payments.{$index}.invoice_id";

            if ($invoice->status !== InvoiceStatus::ISSUED) {
                throw $this->lineError(PaymentException::class, "La factura {$this->label($invoice)} está {$invoice->status->label()}: solo se cobran las emitidas.", 422, 'INVOICE_NOT_PAYABLE', $key);
            }

            if ($invoice->client_id !== $clientId) {
                throw $this->lineError(PaymentException::class, "La factura {$invoice->number} es de {$invoice->customer_name}, no del pagador del lote.", 422, 'PAYMENT_BATCH_INVOICE_PAYER', $key);
            }

            if ($batchDate !== null && $batchDate < $invoice->issue_date->toDateString()) {
                throw $this->lineError(PaymentException::class, "La fecha del lote no puede ser anterior a la emisión de la factura {$invoice->number} ({$invoice->issue_date->format('d/m/Y')}).", 422, 'PAYMENT_DATE_BEFORE_ISSUE', $key);
            }

            $paid[$invoice->id] = Decimal::of($line['amount'], 2);
        }

        $certificates = [];

        foreach (array_values($data['withholdings'] ?? []) as $index => $line) {
            $invoice = $invoices->get((int) $line['invoice_id']);
            $key = "withholdings.{$index}.invoice_id";

            if ($invoice === null) {
                throw ValidationException::withMessages([$key => 'La retención tiene que ser de una factura del lote.']);
            }

            if ($invoice->condition !== InvoiceCondition::CREDIT) {
                throw $this->lineError(InvoiceException::class, "La factura {$invoice->number} es al contado: solo se registra una retención sobre una factura emitida a crédito.", 422, 'INVOICE_NOT_WITHHOLDABLE', $key);
            }

            if ($line['withholding_date'] < $invoice->issue_date->toDateString()) {
                throw $this->lineError(InvoiceException::class, "La retención no puede ser anterior a la emisión de la factura {$invoice->number}.", 422, 'INVOICE_WITHHOLDING_DATE_BEFORE_INVOICE', "withholdings.{$index}.withholding_date");
            }

            $tax = WithholdingTax::from($line['tax']);
            $certificate = "{$invoice->id}|{$tax->value}|{$line['certificate_number']}";
            $duplicate = isset($certificates[$certificate]) || $invoice->withholdings()->registered()
                ->where('tax', $tax)
                ->where('certificate_number', $line['certificate_number'])
                ->exists();

            if ($duplicate) {
                throw $this->lineError(InvoiceException::class, "El comprobante {$line['certificate_number']} ya tiene una retención de {$tax->label()} en la factura {$invoice->number}.", 409, 'INVOICE_WITHHOLDING_DUPLICATE', "withholdings.{$index}.certificate_number");
            }

            $certificates[$certificate] = true;
            $withheld[$invoice->id] = bcadd($withheld[$invoice->id] ?? '0.00', Decimal::of($line['amount'], 2), 2);
        }

        $rows = [];
        $paymentsTotal = $withholdingsTotal = '0.00';

        foreach (array_values($data['payments'] ?? []) as $index => $line) {
            $invoice = $invoices->get((int) $line['invoice_id']);
            $balance = $invoice->balance();
            $payment = $paid[$invoice->id];
            $withholding = $withheld[$invoice->id] ?? '0.00';
            $applied = bcadd($payment, $withholding, 2);

            if (bccomp($applied, $balance, 2) > 0) {
                throw $this->lineError(
                    PaymentException::class,
                    "En la factura {$invoice->number}, el cobro y las retenciones del lote (".Format::money($applied).') superan su saldo ('.Format::money($balance).').',
                    422,
                    'PAYMENT_BATCH_EXCEEDS_BALANCE',
                    "payments.{$index}.amount"
                );
            }

            $paymentsTotal = bcadd($paymentsTotal, $payment, 2);
            $withholdingsTotal = bcadd($withholdingsTotal, $withholding, 2);

            $rows[] = [
                'invoice_id' => $invoice->id,
                'number' => $invoice->number,
                'issue_date' => $invoice->issue_date->toDateString(),
                'condition' => $invoice->condition->value,
                'balance' => $balance,
                'payment_amount' => $payment,
                'withholding_amount' => $withholding,
                'balance_after' => bcsub($balance, $applied, 2),
            ];
        }

        $transfer = isset($data['transfer_amount']) ? Decimal::of($data['transfer_amount'], 2) : null;
        $difference = $transfer === null ? null : bcsub($transfer, $paymentsTotal, 2);
        // COB-07, regla 4: con la marca, lo que falta imputar queda como saldo a favor del pagador.
        $remainder = ! empty($data['credit_remainder']) && $difference !== null && bccomp($difference, '0', 2) > 0 ? $difference : '0.00';

        return [
            'transfer_amount' => $transfer,
            'payments_total' => $paymentsTotal,
            'withholdings_total' => $withholdingsTotal,
            // Transferencia − cobros: positivo, falta imputar; negativo, los cobros superan la transferencia (regla 4).
            'difference_amount' => $difference,
            'credit_remainder_amount' => $remainder,
            'invoices' => $rows,
        ];
    }

    /**
     * @param  array{transfer_amount: string|null, payments_total: string, difference_amount: string|null}  $summary
     */
    private function amountMismatch(array $summary): PaymentException
    {
        $difference = (string) $summary['difference_amount'];
        $missing = bccomp($difference, '0', 2) > 0;
        $detail = $missing
            ? 'falta imputar '.Format::money($difference)
            : 'los cobros la superan en '.Format::money(ltrim($difference, '-'));
        $message = 'Los cobros suman '.Format::money($summary['payments_total']).' y la transferencia es de '
            .Format::money((string) $summary['transfer_amount']).": {$detail}. Un lote se registra con la transferencia imputada entera a sus facturas o, si se marca, con lo que sobra como saldo a favor del pagador.";

        return new PaymentException($message, 422, 'PAYMENT_BATCH_AMOUNT_MISMATCH', ['transfer_amount' => [$message]]);
    }

    /**
     * @param  class-string<AppException>  $class
     */
    private function lineError(string $class, string $message, int $status, string $code, string $key): AppException
    {
        return new $class($message, $status, $code, [$key => [$message]]);
    }

    /**
     * Una regla de un cobro o de una retención que falla al registrarlo (por ejemplo, porque cambió entre la
     * comprobación y el alta) responde su `error_code` de siempre, con la línea en `errors` (regla 5).
     */
    private function forLine(string $key, Closure $register): void
    {
        try {
            $register();
        } catch (PaymentException|InvoiceException $e) {
            throw new ($e::class)($e->getMessage(), $e->getStatus(), $e->getErrorCode(), $e->getErrors() ?? [$key => [$e->getMessage()]]);
        }
    }

    private function label(Invoice $invoice): string
    {
        return $invoice->number ?? "#{$invoice->id}";
    }

    /**
     * Bloquea las facturas, los cobros, el lote y las retenciones, en ese orden y por id. Los documentos de un lote no
     * cambian: se leen sin bloqueo y después se bloquean por su clave.
     *
     * @return array{0: PaymentBatch, 1: Collection<int, Payment>, 2: Collection<int, InvoiceWithholding>, 3: Collection<int, Invoice>}
     */
    private function lockWithDocuments(PaymentBatch $batch): array
    {
        $paymentIds = Payment::where('payment_batch_id', $batch->id)->pluck('id');
        $withholdingIds = InvoiceWithholding::where('payment_batch_id', $batch->id)->pluck('id');
        $invoiceIds = Payment::whereKey($paymentIds)->pluck('invoice_id')->unique()->sort()->values();

        $invoices = Invoice::whereKey($invoiceIds)->orderBy('id')->lockForUpdate()->get();
        $payments = Payment::whereKey($paymentIds)->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (Payment $payment) => $payment->status === PaymentStatus::REGISTERED)
            ->values();
        $batch = PaymentBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
        $withholdings = InvoiceWithholding::whereKey($withholdingIds)->orderBy('id')->lockForUpdate()->get();

        return [$batch, $payments, $withholdings, $invoices];
    }
}
