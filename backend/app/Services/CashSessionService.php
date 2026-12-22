<?php

namespace App\Services;

use App\Enums\CancellationReasonCode;
use App\Enums\CashMovementType;
use App\Enums\CashSessionStatus;
use App\Enums\ClientRefundStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SensitiveOperation;
use App\Exceptions\CashException;
use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\ClientRefund;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sesiones de caja, sus movimientos manuales y el cierre con arqueo (COB-02 a COB-04, reglas 6.41,
 * docs/diseno-cob-caja.md). Operar una caja exige figurar entre sus autorizados; el permiso lo comprueba cada ruta.
 * Orden de bloqueo (regla 20): factura o compra → pago → sesión → serie de recibos; abrir bloquea la caja. Quien cobra,
 * paga o anula bloquea primero su documento (con la primera consulta de la transacción: en MySQL, una lectura común
 * anterior fijaría la foto antes de esperar y el saldo no vería los pagos confirmados entretanto) y después pide la
 * sesión acá. El cierre y los movimientos solo bloquean la sesión: ningún camino va de la sesión al documento.
 */
class CashSessionService
{
    private const RELATIONS = ['register', 'opener', 'closer', 'pendingApproval.requester'];

    public function __construct(
        protected OperationPolicyService $policies
    ) {}

    public function load(CashSession $session): CashSession
    {
        return $session->refresh()->load(self::RELATIONS);
    }

    /**
     * Abre la sesión de una caja activa en la que el usuario está autorizado (reglas 6 y 7). Bloquear la caja ordena
     * las aperturas simultáneas; el índice único de `open_register_id` lo garantiza además en la base.
     */
    public function open(array $data, User $user): CashSession
    {
        return DB::transaction(function () use ($data, $user) {
            $register = CashRegister::whereKey($data['cash_register_id'])->lockForUpdate()->firstOrFail();

            if (! $register->is_active) {
                throw new CashException("La caja {$register->name} está inactiva: no se puede abrir.", 422, 'CASH_REGISTER_INACTIVE');
            }

            $this->ensureAuthorized($register, $user);

            if ($register->currentSession()->exists()) {
                throw $this->alreadyOpen($register);
            }

            try {
                $session = CashSession::create([
                    'cash_register_id' => $register->id,
                    'status' => CashSessionStatus::OPEN,
                    'open_register_id' => $register->id,
                    'opening_amount' => bcadd((string) $data['opening_amount'], '0', 2),
                    'opened_by' => $user->id,
                    'opened_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->alreadyOpen($register);
            }

            return $this->load($session);
        });
    }

    /**
     * Sesiones abiertas que el usuario puede operar: las de las cajas activas en las que está autorizado (regla 10).
     *
     * @return Collection<int, CashSession>
     */
    public function available(User $user): Collection
    {
        return CashSession::query()
            ->open()
            ->whereHas('register', fn (Builder $register) => $register
                ->where('is_active', true)
                ->whereHas('users', fn (Builder $users) => $users->whereKey($user->id)))
            ->with(['register', 'opener'])
            ->orderBy('opened_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * La sesión que toma una operación nueva (reglas 10 y 11), ya bloqueada, o `null` si queda fuera de caja. Se llama
     * dentro de la transacción, con la factura o la compra ya bloqueada.
     */
    public function resolveFor(User $user, ?int $sessionId, bool $isCash): ?CashSession
    {
        if ($sessionId !== null) {
            return $this->lockOperable($sessionId, $user);
        }

        $candidates = $this->available($user);

        if ($candidates->count() > 1) {
            throw new CashException(
                'Tiene más de una caja abierta: elija en qué caja se registra la operación.',
                422,
                'CASH_SESSION_AMBIGUOUS'
            );
        }

        if ($candidates->count() === 1) {
            return $this->lockOperable($candidates->first()->id, $user);
        }

        if ($isCash && config('cash.session_required')) {
            throw new CashException(
                'Para operar en efectivo hay que abrir una caja: no tiene ninguna caja abierta en la que esté autorizado.',
                422,
                'CASH_SESSION_REQUIRED'
            );
        }

        return null;
    }

    /**
     * La sesión de la anulación de un cobro o de un pago a proveedor (regla 14): la suya si sigue abierta; si ya cerró,
     * una abierta de quien anula, como una operación nueva. Con el cierre pendiente de aprobación, la anulación espera
     * esa decisión (P-6).
     */
    public function forCancellation(?int $originalSessionId, User $user, ?int $sessionId, bool $isCash): ?CashSession
    {
        if ($originalSessionId !== null) {
            $original = CashSession::with('register')->whereKey($originalSessionId)->lockForUpdate()->firstOrFail();

            if ($original->status === CashSessionStatus::OPEN) {
                return $original;
            }

            if ($original->status === CashSessionStatus::CLOSING) {
                throw new CashException(
                    "La caja {$original->register->name} tiene el cierre pendiente de aprobación: la anulación espera esa decisión.",
                    409,
                    'CASH_SESSION_NOT_OPEN'
                );
            }
        }

        return $this->resolveFor($user, $sessionId, $isCash);
    }

    /**
     * La sesión guardada en la solicitud de SEG-04 al pedir la anulación (regla 14, P-7). Si ya no está abierta, la
     * aprobación no sigue: la solicitud queda pendiente para retirarla y pedirla de nuevo.
     */
    public function forApproved(OperationApproval $approval): ?CashSession
    {
        if ($approval->cash_session_id === null) {
            return null;
        }

        $session = CashSession::with('register')->whereKey($approval->cash_session_id)->lockForUpdate()->firstOrFail();

        if ($session->status !== CashSessionStatus::OPEN) {
            throw new CashException(
                "La caja {$session->register->name}, elegida al pedir la anulación, ya no está abierta: retire la solicitud y vuelva a pedirla.",
                409,
                'CASH_SESSION_NOT_OPEN'
            );
        }

        return $session;
    }

    public function registerMovement(CashSession $session, array $data, User $user): CashMovement
    {
        return DB::transaction(function () use ($session, $data, $user) {
            $session = $this->lockOperable($session->id, $user);

            $movement = $session->movements()->create([
                'type' => CashMovementType::from($data['type']),
                'amount' => bcadd((string) $data['amount'], '0', 2),
                'description' => $data['description'],
                'status' => PaymentStatus::REGISTERED,
                'created_by' => $user->id,
            ]);

            return $movement->load('creator');
        });
    }

    /**
     * Un movimiento manual se anula solo mientras su sesión está abierta; después se corrige con uno contrario (P-4).
     */
    public function cancelMovement(CashMovement $movement, string $reason, User $user, ?CancellationReasonCode $reasonCode = null): CashMovement
    {
        return DB::transaction(function () use ($movement, $reason, $user, $reasonCode) {
            $session = CashSession::whereKey($movement->cash_session_id)->lockForUpdate()->firstOrFail();
            $movement = CashMovement::whereKey($movement->id)->lockForUpdate()->firstOrFail();

            if ($movement->status !== PaymentStatus::REGISTERED) {
                throw new CashException('El movimiento de caja ya está anulado.', 422, 'CASH_MOVEMENT_NOT_CANCELLABLE');
            }

            if ($session->status !== CashSessionStatus::OPEN) {
                throw new CashException(
                    'El movimiento solo se anula mientras su sesión está abierta: registre un movimiento contrario en una caja abierta.',
                    422,
                    'CASH_MOVEMENT_NOT_CANCELLABLE'
                );
            }

            $movement->update([
                'status' => PaymentStatus::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancellation_reason' => $reason,
                'cancellation_reason_code' => $reasonCode,
            ]);

            return $movement->load(['creator', 'canceller']);
        });
    }

    /**
     * Cierre con arqueo (reglas 17 y 19). Con la sesión bloqueada, el esperado no cambia hasta el final: un cobro
     * simultáneo entra antes o se rechaza (regla 20). Con diferencia, la justificación es obligatoria (D-16) y, si la
     * política de SEG-04 lo pide, la sesión queda `closing` hasta que otro usuario decida.
     */
    public function close(CashSession $session, array $data, User $user): CashSession|OperationApproval
    {
        return DB::transaction(function () use ($session, $data, $user) {
            $session = $this->lockOperable($session->id, $user);

            $expected = $this->summary($session)['expected_cash'];
            $counted = bcadd((string) $data['counted_cash'], '0', 2);
            $difference = bcsub($counted, $expected, 2);
            $reason = trim((string) ($data['difference_reason'] ?? ''));

            if (bccomp($difference, '0', 2) !== 0 && $reason === '') {
                throw ValidationException::withMessages([
                    'difference_reason' => "El contado difiere del esperado ({$expected}): la justificación es obligatoria.",
                ]);
            }

            $session->update([
                'expected_cash' => $expected,
                'counted_cash' => $counted,
                'difference' => $difference,
                'difference_reason' => $reason === '' ? null : $reason,
                'closed_by' => $user->id,
            ]);

            if (bccomp($difference, '0', 2) !== 0
                && ($approval = $this->policies->requestIfRequired(SensitiveOperation::CASH_SESSION_DIFFERENCE, $session, $reason, null, $user))) {
                $session->update(['status' => CashSessionStatus::CLOSING]);

                return $approval;
            }

            return $this->finish($session);
        });
    }

    /**
     * Aprobado el cierre con diferencia (SEG-04): la sesión queda cerrada con el conteo que se pidió.
     */
    public function completeApprovedClose(CashSession $session): CashSession
    {
        $session = CashSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

        if ($session->status !== CashSessionStatus::CLOSING) {
            throw new CashException('La sesión de caja no tiene un cierre pendiente de aprobación.', 409, 'CASH_SESSION_NOT_OPEN');
        }

        return $this->finish($session);
    }

    /**
     * Rechazado o retirado el cierre con diferencia: la sesión vuelve a `open` y se borra el conteo, hay que contar de
     * nuevo (P-2).
     */
    public function reopenAfterDecision(CashSession $session): void
    {
        $session = CashSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

        if ($session->status !== CashSessionStatus::CLOSING) {
            return;
        }

        $session->update([
            'status' => CashSessionStatus::OPEN,
            'expected_cash' => null,
            'counted_cash' => null,
            'difference' => null,
            'difference_reason' => null,
            'closed_by' => null,
        ]);
    }

    /**
     * Efectivo esperado y su desglose (regla 16), el resumen por medio y los cheques (regla 18), calculados por el
     * backend. Los cobros cuentan por su monto: el vuelto ya se entregó en el momento.
     *
     * @return array<string, mixed>
     */
    public function summary(CashSession $session): array
    {
        $cashIn = $this->sum(Payment::query()->where('cash_session_id', $session->id)->where('method', PaymentMethod::CASH));
        $cashInCancelled = $this->sum(Payment::query()->where('cancel_cash_session_id', $session->id)->where('method', PaymentMethod::CASH));
        $cashOut = $this->sum(SupplierPayment::query()->where('cash_session_id', $session->id)->where('method', PaymentMethod::CASH));
        $cashOutCancelled = $this->sum(SupplierPayment::query()->where('cancel_cash_session_id', $session->id)->where('method', PaymentMethod::CASH));
        // COB-07, regla 10: las devoluciones de dinero en efectivo salen de la caja. La que espera su aprobación o no se
        // aprobó nunca salió; la anulada salió en su sesión y vuelve en la de la anulación.
        $refunds = $this->sum(ClientRefund::query()->where('cash_session_id', $session->id)->where('method', PaymentMethod::CASH)
            ->whereIn('status', [ClientRefundStatus::REGISTERED, ClientRefundStatus::CANCELLED]));
        $refundsCancelled = $this->sum(ClientRefund::query()->where('cancel_cash_session_id', $session->id)->where('method', PaymentMethod::CASH));

        $movements = CashMovement::query()
            ->where('cash_session_id', $session->id)
            ->registered()
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->toBase()
            ->pluck('total', 'type');

        $movement = fn (CashMovementType $type) => Decimal::of($movements->get($type->value), 2);

        $breakdown = [
            'opening_amount' => Decimal::of($session->opening_amount, 2),
            'payments' => $cashIn,
            'payments_cancelled' => $cashInCancelled,
            'supplier_payments' => $cashOut,
            'supplier_payments_cancelled' => $cashOutCancelled,
            'client_refunds' => $refunds,
            'client_refunds_cancelled' => $refundsCancelled,
            'income' => $movement(CashMovementType::INCOME),
            'expense' => $movement(CashMovementType::EXPENSE),
            'withdrawal' => $movement(CashMovementType::WITHDRAWAL),
        ];

        $expected = bcadd($breakdown['opening_amount'], $cashIn, 2);
        $expected = bcsub($expected, $cashInCancelled, 2);
        $expected = bcsub($expected, $cashOut, 2);
        $expected = bcadd($expected, $cashOutCancelled, 2);
        $expected = bcsub($expected, $refunds, 2);
        $expected = bcadd($expected, $refundsCancelled, 2);
        $expected = bcadd($expected, $breakdown['income'], 2);
        $expected = bcsub($expected, $breakdown['expense'], 2);
        $expected = bcsub($expected, $breakdown['withdrawal'], 2);

        return [
            'expected_cash' => $expected,
            'breakdown' => $breakdown,
            'payments_by_method' => $this->byMethod(Payment::class, $session),
            'supplier_payments_by_method' => $this->byMethod(SupplierPayment::class, $session),
            'client_refunds_by_method' => $this->byMethod(ClientRefund::class, $session),
            'checks' => Payment::query()
                ->with('invoice')
                ->where('cash_session_id', $session->id)
                ->where('method', PaymentMethod::CHECK)
                ->orderBy('id')
                ->get()
                ->map(fn (Payment $payment) => [
                    'id' => $payment->id,
                    'amount' => $payment->amount,
                    'bank' => $payment->bank,
                    'reference' => $payment->reference,
                    'invoice_number' => $payment->invoice?->number,
                    'customer_name' => $payment->invoice?->customer_name,
                    'status' => ['value' => $payment->status->value, 'label' => $payment->status->label()],
                ])
                ->all(),
        ];
    }

    /**
     * La sesión ya bloqueada, si el usuario puede operarla: caja activa, usuario autorizado y sesión abierta.
     */
    private function lockOperable(int $sessionId, User $user): CashSession
    {
        $session = CashSession::with('register')->whereKey($sessionId)->lockForUpdate()->firstOrFail();

        if (! $session->register->is_active) {
            throw new CashException("La caja {$session->register->name} está inactiva.", 422, 'CASH_REGISTER_INACTIVE');
        }

        $this->ensureAuthorized($session->register, $user);

        if ($session->status !== CashSessionStatus::OPEN) {
            throw new CashException(
                $session->status === CashSessionStatus::CLOSING
                    ? "La caja {$session->register->name} tiene el cierre pendiente de aprobación: no admite operaciones."
                    : "La sesión de la caja {$session->register->name} ya está cerrada.",
                409,
                'CASH_SESSION_NOT_OPEN'
            );
        }

        return $session;
    }

    private function ensureAuthorized(CashRegister $register, User $user): void
    {
        if (! $register->authorizes($user)) {
            throw new CashException(
                "No está autorizado para operar la caja {$register->name}.",
                403,
                'CASH_REGISTER_NOT_AUTHORIZED'
            );
        }
    }

    private function alreadyOpen(CashRegister $register): CashException
    {
        return new CashException("La caja {$register->name} ya tiene una sesión abierta.", 409, 'CASH_SESSION_ALREADY_OPEN');
    }

    private function finish(CashSession $session): CashSession
    {
        $session->update([
            'status' => CashSessionStatus::CLOSED,
            'open_register_id' => null,
            'closed_at' => now(),
        ]);

        return $this->load($session);
    }

    private function sum(Builder $query): string
    {
        return Decimal::of($query->sum('amount'), 2);
    }

    /**
     * Por medio de pago: lo registrado en la sesión y lo anulado en ella (cantidad y total).
     *
     * @param  class-string<Payment|SupplierPayment|ClientRefund>  $model
     * @return array<int, array<string, mixed>>
     */
    private function byMethod(string $model, CashSession $session): array
    {
        $group = fn (string $column) => $model::query()
            ->where($column, $session->id)
            // Una devolución en aprobación o no aprobada nunca salió (COB-07).
            ->when($model === ClientRefund::class && $column === 'cash_session_id', fn ($q) => $q
                ->whereIn('status', [ClientRefundStatus::REGISTERED, ClientRefundStatus::CANCELLED]))
            ->selectRaw('method, COUNT(*) as items, SUM(amount) as total')
            ->groupBy('method')
            ->get()
            ->keyBy(fn ($row) => $row->getRawOriginal('method'));

        $registered = $group('cash_session_id');
        $cancelled = $group('cancel_cash_session_id');

        return array_map(fn (PaymentMethod $method) => [
            'method' => $method->value,
            'label' => $method->label(),
            'count' => (int) ($registered->get($method->value)?->items ?? 0),
            'total' => Decimal::of($registered->get($method->value)?->total, 2),
            'cancelled_count' => (int) ($cancelled->get($method->value)?->items ?? 0),
            'cancelled_total' => Decimal::of($cancelled->get($method->value)?->total, 2),
        ], PaymentMethod::cases());
    }
}
