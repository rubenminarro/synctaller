<?php

namespace App\Services;

use App\Enums\CancellationReasonCode;
use App\Enums\OperationApprovalStatus;
use App\Enums\PaymentBatchStatus;
use App\Enums\PaymentSettlementStatus;
use App\Enums\ReconciliationMovementType;
use App\Enums\SensitiveOperation;
use App\Exceptions\PaymentSettlementException;
use App\Models\Invoice;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Models\PaymentBatch;
use App\Models\PaymentBatchSettlement;
use App\Models\PaymentSettlement;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Acreditación de los lotes de pago (CON-03, reglas 11 a 13 del diseño, reglas de negocio 6.50). La transferencia de un
 * lote es un solo movimiento del banco: se confirma, se rechaza y se anula sobre el lote. Cada cobro recibe su fila de
 * `payment_settlements`, así el estado "pendiente", `PAYMENT_SETTLED` y la columna única `open_payment_id` siguen
 * valiendo. Nunca cambia los cobros ni el saldo de las facturas (C3-D01).
 *
 * Bloqueo en el orden de la anulación del cobro: facturas → cobros → lote → acreditaciones, las facturas y los cobros
 * por id ascendente.
 */
class PaymentBatchSettlementService
{
    public function __construct(
        protected OperationPolicyService $policies,
        protected PaymentSettlementService $settlements,
        protected InternalNotificationService $notifications,
        protected BankReconciliationService $reconciliations
    ) {}

    /**
     * Confirma que la transferencia llegó (regla 11, con la regla 5 de CON-02). Con diferencia, si la política lo pide
     * (`settlement_difference`, SEG-04), la acreditación y sus filas quedan `awaiting_approval` y se devuelve la
     * solicitud.
     *
     * @param  array{bank_account_id: int, credited_on: string, credited_amount: int|string, bank_charges?: int|string|null, difference_reason?: string|null, notes?: string|null}  $data
     */
    public function confirm(PaymentBatch $batch, array $data, User $user): PaymentBatchSettlement|OperationApproval
    {
        return DB::transaction(function () use ($batch, $data, $user) {
            [$batch, $payments] = $this->lockSettleable($batch);

            $account = $this->settlements->activeAccount((int) $data['bank_account_id']);
            $creditedOn = Carbon::parse($data['credited_on'])->startOfDay();

            if ($creditedOn->lt($batch->batch_date)) {
                throw new PaymentSettlementException(
                    "La acreditación no puede ser anterior al lote ({$batch->batch_date->format('d/m/Y')}).",
                    422,
                    'SETTLEMENT_DATE_BEFORE_PAYMENT'
                );
            }

            $credited = bcadd((string) $data['credited_amount'], '0', 2);
            $charges = bcadd((string) ($data['bank_charges'] ?? 0), '0', 2);
            $difference = bcsub(bcadd($credited, $charges, 2), (string) $batch->transfer_amount, 2);
            $reason = trim((string) ($data['difference_reason'] ?? ''));
            $hasDifference = bccomp($difference, '0', 2) !== 0;

            if ($hasDifference && $reason === '') {
                throw ValidationException::withMessages([
                    'difference_reason' => 'Lo acreditado más los gastos bancarios no coincide con la transferencia del lote: el motivo de la diferencia es obligatorio.',
                ]);
            }

            $settlement = $this->createOpen([
                'payment_batch_id' => $batch->id,
                'open_payment_batch_id' => $batch->id,
                'status' => PaymentSettlementStatus::CONFIRMED,
                'bank_account_id' => $account->id,
                'credited_on' => $creditedOn->toDateString(),
                'credited_amount' => $credited,
                'bank_charges' => $charges,
                'difference_amount' => $difference,
                'difference_reason' => $hasDifference ? $reason : null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $user->id,
            ]);

            foreach ($payments as $payment) {
                $this->settlements->createOpen([
                    'payment_id' => $payment->id,
                    'payment_batch_settlement_id' => $settlement->id,
                    'open_payment_id' => $payment->id,
                    'status' => PaymentSettlementStatus::CONFIRMED,
                    'bank_account_id' => $account->id,
                    'credited_on' => $creditedOn->toDateString(),
                    'credited_amount' => $payment->amount,
                    'bank_charges' => '0.00',
                    // La diferencia y los gastos del lote quedan en la cabecera (sección 4 del diseño).
                    'difference_amount' => '0.00',
                    'created_by' => $user->id,
                ]);
            }

            if ($hasDifference
                && ($approval = $this->policies->requestIfRequired(SensitiveOperation::SETTLEMENT_DIFFERENCE, $settlement, $reason, null, $user))) {
                $settlement->update(['status' => PaymentSettlementStatus::AWAITING_APPROVAL]);
                $this->updateLines($settlement, ['status' => PaymentSettlementStatus::AWAITING_APPROVAL]);

                return $approval;
            }

            return $this->load($settlement);
        });
    }

    /**
     * La transferencia no llegó (reglas 11 y 13): el lote sigue registrado hasta que el administrador lo anula, y se le
     * avisa.
     */
    public function reject(PaymentBatch $batch, string $reason, User $user): PaymentBatchSettlement
    {
        return DB::transaction(function () use ($batch, $reason, $user) {
            [$batch, $payments] = $this->lockSettleable($batch);

            $settlement = $this->createOpen([
                'payment_batch_id' => $batch->id,
                'open_payment_batch_id' => $batch->id,
                'status' => PaymentSettlementStatus::REJECTED,
                'rejection_reason' => $reason,
                'created_by' => $user->id,
            ]);

            foreach ($payments as $payment) {
                $this->settlements->createOpen([
                    'payment_id' => $payment->id,
                    'payment_batch_settlement_id' => $settlement->id,
                    'open_payment_id' => $payment->id,
                    'status' => PaymentSettlementStatus::REJECTED,
                    'rejection_reason' => $reason,
                    'created_by' => $user->id,
                ]);
            }

            $this->notifications->paymentBatchSettlementRejected($settlement, $user);

            return $this->load($settlement);
        });
    }

    /**
     * Anula una acreditación confirmada o rechazada del lote, con todas sus filas: el lote vuelve a pendientes. Solo
     * administrador (CON-02, P-4).
     */
    public function cancel(PaymentBatchSettlement $settlement, string $reason, User $user, ?CancellationReasonCode $reasonCode = null): PaymentBatchSettlement
    {
        return DB::transaction(function () use ($settlement, $reason, $user, $reasonCode) {
            $settlement = $this->lockWithPayments($settlement);

            if (! in_array($settlement->status, [PaymentSettlementStatus::CONFIRMED, PaymentSettlementStatus::REJECTED], true)) {
                throw new PaymentSettlementException(
                    $settlement->status === PaymentSettlementStatus::AWAITING_APPROVAL
                        ? 'La acreditación espera la aprobación de su diferencia: primero se decide o se retira la solicitud.'
                        : 'La acreditación ya está anulada.',
                    409,
                    'SETTLEMENT_NOT_CANCELLABLE'
                );
            }

            // CON-04, regla 13: conciliada en una conciliación vigente, primero se desmarca o se anula la conciliación.
            $this->reconciliations->ensureNotReconciled(ReconciliationMovementType::PAYMENT_BATCH_SETTLEMENT, $settlement->id);

            $this->close($settlement, $user->id, $reason, $reasonCode);

            return $this->load($settlement);
        });
    }

    /**
     * Aprobada la diferencia (SEG-04): la acreditación del lote queda confirmada, con todas sus filas.
     */
    public function completeApproved(PaymentBatchSettlement $settlement): PaymentBatchSettlement
    {
        $settlement = $this->lockWithPayments($settlement);

        if ($settlement->status !== PaymentSettlementStatus::AWAITING_APPROVAL) {
            throw new PaymentSettlementException(
                'La acreditación no tiene una diferencia pendiente de aprobación.',
                409,
                'SETTLEMENT_NOT_CANCELLABLE'
            );
        }

        $settlement->update(['status' => PaymentSettlementStatus::CONFIRMED]);
        $this->updateLines($settlement, ['status' => PaymentSettlementStatus::CONFIRMED]);

        return $settlement;
    }

    /**
     * Rechazada o retirada la diferencia: la acreditación se anula con sus filas y el lote vuelve a pendientes.
     */
    public function dropAfterDecision(PaymentBatchSettlement $settlement, OperationApproval $approval): void
    {
        $settlement = $this->lockWithPayments($settlement);

        if ($settlement->status !== PaymentSettlementStatus::AWAITING_APPROVAL) {
            return;
        }

        $reason = $approval->status === OperationApprovalStatus::WITHDRAWN
            ? 'Solicitud de aprobación retirada por quien la pidió.'
            : "Diferencia no aprobada: {$approval->decision_notes}";

        $this->close($settlement, $approval->decided_by, $reason, null);
    }

    public function load(PaymentBatchSettlement $settlement): PaymentBatchSettlement
    {
        return $settlement->load(['batch.client', 'bankAccount', 'creator', 'canceller', 'pendingApproval.requester', 'reconciliationItem.reconciliation.bankAccount']);
    }

    private function close(PaymentBatchSettlement $settlement, int $userId, string $reason, ?CancellationReasonCode $reasonCode): void
    {
        $cancellation = [
            'cancelled_at' => now(),
            'cancelled_by' => $userId,
            'cancellation_reason' => $reason,
            'cancellation_reason_code' => $reasonCode,
        ];

        $settlement->update(['status' => PaymentSettlementStatus::CANCELLED, 'open_payment_batch_id' => null, ...$cancellation]);
        $this->updateLines($settlement, ['status' => PaymentSettlementStatus::CANCELLED, 'open_payment_id' => null, ...$cancellation]);
    }

    /**
     * Una por una, no en masa: así cada fila deja su traza en la auditoría.
     */
    private function updateLines(PaymentBatchSettlement $settlement, array $attributes): void
    {
        $settlement->lines()->orderBy('id')->get()->each(fn (PaymentSettlement $line) => $line->update($attributes));
    }

    /**
     * Crea la acreditación vigente del lote. La columna única `open_payment_batch_id` impide dos vigentes del mismo lote
     * aunque la comprobación previa no las haya visto.
     */
    private function createOpen(array $attributes): PaymentBatchSettlement
    {
        try {
            return PaymentBatchSettlement::create($attributes);
        } catch (UniqueConstraintViolationException) {
            throw $this->alreadySettled();
        }
    }

    private function alreadySettled(): PaymentSettlementException
    {
        return new PaymentSettlementException(
            'El lote ya tiene una acreditación vigente: para cambiarla, el administrador la anula y se carga de nuevo.',
            409,
            'PAYMENT_ALREADY_SETTLED'
        );
    }

    /**
     * Bloquea las facturas, los cobros y el lote, y comprueba que el lote se pueda acreditar ahora.
     *
     * @return array{0: PaymentBatch, 1: Collection<int, Payment>}
     */
    private function lockSettleable(PaymentBatch $batch): array
    {
        $paymentIds = Payment::where('payment_batch_id', $batch->id)->pluck('id');
        $invoiceIds = Payment::whereKey($paymentIds)->pluck('invoice_id')->unique()->sort()->values();

        Invoice::whereKey($invoiceIds)->orderBy('id')->lockForUpdate()->get();
        $payments = Payment::whereKey($paymentIds)->orderBy('id')->lockForUpdate()->get();
        $batch = PaymentBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();

        if ($batch->status !== PaymentBatchStatus::REGISTERED) {
            throw new PaymentSettlementException('El lote está anulado: no se acredita.', 422, 'PAYMENT_NOT_SETTLEABLE');
        }

        // Sin bloqueo, como en PaymentSettlementService::lockSettleable: el lote bloqueado ordena a quienes lo
        // acreditan, y la columna única frena lo que esta lectura no vea.
        if (PaymentBatchSettlement::where('payment_batch_id', $batch->id)->open()->exists()) {
            throw $this->alreadySettled();
        }

        return [$batch, $payments];
    }

    /**
     * Bloquea las facturas y los cobros del lote (por id), después el lote, la acreditación y sus filas.
     */
    private function lockWithPayments(PaymentBatchSettlement $settlement): PaymentBatchSettlement
    {
        $lines = PaymentSettlement::where('payment_batch_settlement_id', $settlement->id)->get(['id', 'payment_id']);
        $invoiceIds = Payment::whereKey($lines->pluck('payment_id'))->pluck('invoice_id')->unique()->sort()->values();

        Invoice::whereKey($invoiceIds)->orderBy('id')->lockForUpdate()->get();
        Payment::whereKey($lines->pluck('payment_id'))->orderBy('id')->lockForUpdate()->get();
        PaymentBatch::whereKey($settlement->payment_batch_id)->lockForUpdate()->first();
        $settlement = PaymentBatchSettlement::whereKey($settlement->id)->lockForUpdate()->firstOrFail();
        PaymentSettlement::whereKey($lines->pluck('id'))->orderBy('id')->lockForUpdate()->get();

        return $settlement;
    }
}
