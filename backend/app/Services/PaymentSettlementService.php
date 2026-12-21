<?php

namespace App\Services;

use App\Enums\CancellationReasonCode;
use App\Enums\OperationApprovalStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentSettlementStatus;
use App\Enums\PaymentStatus;
use App\Enums\ReconciliationMovementType;
use App\Enums\SensitiveOperation;
use App\Exceptions\PaymentSettlementException;
use App\Models\BankAccount;
use App\Models\Invoice;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Models\PaymentSettlement;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Acreditación de los cobros por transferencia y cheque (CON-02a, reglas de negocio 6.49, docs/diseno-con-02.md). La
 * acreditación nunca cambia el cobro ni el saldo de la factura (C3-D01, C4-D01). Bloqueo en el orden de la anulación
 * del cobro: factura → cobro → acreditación, así las dos operaciones se esperan.
 */
class PaymentSettlementService
{
    public function __construct(
        protected OperationPolicyService $policies,
        protected InternalNotificationService $notifications,
        protected BankReconciliationService $reconciliations
    ) {}

    /**
     * Confirma que el dinero llegó (reglas 5 y 6). Con diferencia, si la política lo pide (SEG-04, C4-D04), la
     * acreditación queda `awaiting_approval` y se devuelve la solicitud.
     *
     * @param  array{bank_account_id: int, credited_on: string, credited_amount: int|string, bank_charges?: int|string|null, difference_reason?: string|null, notes?: string|null}  $data
     */
    public function confirm(Payment $payment, array $data, User $user): PaymentSettlement|OperationApproval
    {
        return DB::transaction(function () use ($payment, $data, $user) {
            $payment = $this->lockSettleable($payment);

            if ($payment->method === PaymentMethod::CARD) {
                throw new PaymentSettlementException(
                    'Los cobros con tarjeta se acreditan con la liquidación de la procesadora.',
                    422,
                    'PAYMENT_NOT_SETTLEABLE'
                );
            }

            $account = $this->activeAccount((int) $data['bank_account_id']);
            $creditedOn = Carbon::parse($data['credited_on'])->startOfDay();

            if ($creditedOn->lt($payment->payment_date)) {
                throw new PaymentSettlementException(
                    "La acreditación no puede ser anterior al cobro ({$payment->payment_date->format('d/m/Y')}).",
                    422,
                    'SETTLEMENT_DATE_BEFORE_PAYMENT'
                );
            }

            $credited = bcadd((string) $data['credited_amount'], '0', 2);
            $charges = bcadd((string) ($data['bank_charges'] ?? 0), '0', 2);
            $difference = bcsub(bcadd($credited, $charges, 2), (string) $payment->amount, 2);
            $reason = trim((string) ($data['difference_reason'] ?? ''));
            $hasDifference = bccomp($difference, '0', 2) !== 0;

            if ($hasDifference && $reason === '') {
                throw ValidationException::withMessages([
                    'difference_reason' => 'Lo acreditado más los gastos bancarios no coincide con el cobro: el motivo de la diferencia es obligatorio.',
                ]);
            }

            $settlement = $this->createOpen([
                'payment_id' => $payment->id,
                'open_payment_id' => $payment->id,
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

            if ($hasDifference
                && ($approval = $this->policies->requestIfRequired(SensitiveOperation::SETTLEMENT_DIFFERENCE, $settlement, $reason, null, $user))) {
                $settlement->update(['status' => PaymentSettlementStatus::AWAITING_APPROVAL]);

                return $approval;
            }

            return $this->load($settlement);
        });
    }

    /**
     * El dinero no llegó (regla 7): el cobro sigue registrado hasta que el administrador lo anula, y se le avisa (P-6).
     * Vale también para la tarjeta: la procesadora no pagó ese cobro (regla 11).
     */
    public function reject(Payment $payment, string $reason, User $user): PaymentSettlement
    {
        return DB::transaction(function () use ($payment, $reason, $user) {
            $payment = $this->lockSettleable($payment);

            $settlement = $this->createOpen([
                'payment_id' => $payment->id,
                'open_payment_id' => $payment->id,
                'status' => PaymentSettlementStatus::REJECTED,
                'rejection_reason' => $reason,
                'created_by' => $user->id,
            ]);

            $this->notifications->paymentSettlementRejected($settlement, $user);

            return $this->load($settlement);
        });
    }

    /**
     * Anula una acreditación confirmada o rechazada (regla 12): el cobro vuelve a pendientes. Solo administrador (P-4).
     */
    public function cancel(PaymentSettlement $settlement, string $reason, User $user, ?CancellationReasonCode $reasonCode = null): PaymentSettlement
    {
        return DB::transaction(function () use ($settlement, $reason, $user, $reasonCode) {
            $settlement = $this->lockWithPayment($settlement);

            // CON-02b (Q-3): la línea de una liquidación de tarjeta se anula con toda la liquidación, así su cabecera
            // nunca queda descuadrada.
            if ($settlement->card_settlement_id !== null) {
                throw new PaymentSettlementException(
                    'El cobro se acreditó con una liquidación de tarjeta: para sacarlo, el administrador anula la liquidación y la carga de nuevo.',
                    409,
                    'SETTLEMENT_NOT_CANCELLABLE'
                );
            }

            // CON-03: la fila de un cobro de un lote se anula con la acreditación del lote.
            if ($settlement->payment_batch_settlement_id !== null) {
                throw new PaymentSettlementException(
                    'El cobro se acreditó con su lote de pago: para sacarlo, el administrador anula la acreditación del lote.',
                    409,
                    'SETTLEMENT_NOT_CANCELLABLE'
                );
            }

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
            $this->reconciliations->ensureNotReconciled(ReconciliationMovementType::PAYMENT_SETTLEMENT, $settlement->id);

            $this->close($settlement, $user->id, $reason, $reasonCode);

            return $this->load($settlement);
        });
    }

    /**
     * Aprobada la diferencia (SEG-04): la acreditación queda confirmada tal como se pidió.
     */
    public function completeApproved(PaymentSettlement $settlement): PaymentSettlement
    {
        $settlement = $this->lockWithPayment($settlement);

        if ($settlement->status !== PaymentSettlementStatus::AWAITING_APPROVAL) {
            throw new PaymentSettlementException(
                'La acreditación no tiene una diferencia pendiente de aprobación.',
                409,
                'SETTLEMENT_NOT_CANCELLABLE'
            );
        }

        $settlement->update(['status' => PaymentSettlementStatus::CONFIRMED]);

        return $settlement;
    }

    /**
     * Rechazada o retirada la diferencia: la acreditación se anula y el cobro vuelve a pendientes, para cargarla de
     * nuevo con los datos correctos.
     */
    public function dropAfterDecision(PaymentSettlement $settlement, OperationApproval $approval): void
    {
        $settlement = $this->lockWithPayment($settlement);

        if ($settlement->status !== PaymentSettlementStatus::AWAITING_APPROVAL) {
            return;
        }

        $reason = $approval->status === OperationApprovalStatus::WITHDRAWN
            ? 'Solicitud de aprobación retirada por quien la pidió.'
            : "Diferencia no aprobada: {$approval->decision_notes}";

        $this->close($settlement, $approval->decided_by, $reason, null);
    }

    public function load(PaymentSettlement $settlement): PaymentSettlement
    {
        return $settlement->load(['payment.invoice', 'bankAccount', 'cardSettlement.processor', 'batchSettlement.batch', 'creator', 'canceller', 'pendingApproval.requester', 'reconciliationItem.reconciliation.bankAccount']);
    }

    private function close(PaymentSettlement $settlement, int $userId, string $reason, ?CancellationReasonCode $reasonCode): void
    {
        $settlement->update([
            'status' => PaymentSettlementStatus::CANCELLED,
            'open_payment_id' => null,
            'cancelled_at' => now(),
            'cancelled_by' => $userId,
            'cancellation_reason' => $reason,
            'cancellation_reason_code' => $reasonCode,
        ]);
    }

    /**
     * Bloquea la factura y el cobro, y comprueba que el cobro se pueda acreditar ahora (reglas 1 a 3).
     */
    private function lockSettleable(Payment $payment): Payment
    {
        Invoice::whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();
        $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

        if ($payment->status !== PaymentStatus::REGISTERED || ! $payment->isSettleable()) {
            throw new PaymentSettlementException(
                $payment->status !== PaymentStatus::REGISTERED
                    ? 'El cobro está anulado: no se acredita.'
                    : 'Los cobros en efectivo no se acreditan: van a la caja.',
                422,
                'PAYMENT_NOT_SETTLEABLE'
            );
        }

        // CON-03, regla 12: la transferencia de un lote es un solo movimiento del banco; se acredita por el lote.
        if ($payment->payment_batch_id !== null) {
            throw new PaymentSettlementException(
                'El cobro es parte de un lote de pago: se acredita o se rechaza con el lote entero.',
                422,
                'PAYMENT_IN_BATCH'
            );
        }

        // Lectura sin bloqueo: el cobro bloqueado ya ordena a quienes lo acreditan. Con `lockForUpdate`, una búsqueda sin
        // resultado bloquea el hueco del índice y dos acreditaciones de cobros distintos se trababan al insertar
        // (deadlock en MySQL, encontrado en CON-02b). Si igual se cruzan, lo frena la columna única (`createOpen`).
        if (PaymentSettlement::where('payment_id', $payment->id)->open()->exists()) {
            throw $this->alreadySettled();
        }

        return $payment;
    }

    /**
     * Crea una acreditación vigente. La columna única `open_payment_id` impide dos vigentes del mismo cobro aunque la
     * comprobación previa no las haya visto: también vale para las líneas de una liquidación de tarjeta (CON-02b).
     */
    public function createOpen(array $attributes): PaymentSettlement
    {
        try {
            return PaymentSettlement::create($attributes);
        } catch (UniqueConstraintViolationException) {
            throw $this->alreadySettled();
        }
    }

    private function alreadySettled(): PaymentSettlementException
    {
        return new PaymentSettlementException(
            'El cobro ya tiene una acreditación vigente: para cambiarla, el administrador la anula y se carga de nuevo.',
            409,
            'PAYMENT_ALREADY_SETTLED'
        );
    }

    private function lockWithPayment(PaymentSettlement $settlement): PaymentSettlement
    {
        $payment = Payment::whereKey($settlement->payment_id)->firstOrFail();
        Invoice::whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();
        Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

        return PaymentSettlement::whereKey($settlement->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Una cuenta inactiva no se elige en operaciones nuevas (CON-01, regla 3). También la usa la liquidación de
     * tarjeta (CON-02b).
     */
    public function activeAccount(int $id): BankAccount
    {
        $account = BankAccount::whereKey($id)->sharedLock()->firstOrFail();

        if (! $account->is_active) {
            throw new PaymentSettlementException(
                "La cuenta {$account->name} está inactiva: no se puede elegir.",
                422,
                'BANK_ACCOUNT_INACTIVE'
            );
        }

        return $account;
    }
}
