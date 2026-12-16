<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\CashMovementType;
use App\Enums\PaymentStatus;
use App\Exceptions\CashException;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Movimiento manual de efectivo de una sesión de caja (COB-03, reglas 6.41): ingreso, egreso o retiro. No se edita
 * ni se elimina: se anula con motivo, solo mientras su sesión está abierta. Usa los estados de los pagos.
 */
class CashMovement extends Model
{
    use Auditable;

    /**
     * Campos que pueden cambiar una vez registrado (solo la anulación).
     */
    private const CANCELLATION_FIELDS = ['status', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'cancellation_reason_code', 'updated_at'];

    protected $fillable = [
        'cash_session_id',
        'type',
        'amount',
        'description',
        'status',
        'created_by',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'cancellation_reason_code',
    ];

    protected function casts(): array
    {
        return [
            'type' => CashMovementType::class,
            'status' => PaymentStatus::class,
            'amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (CashMovement $movement) {
            $original = PaymentStatus::from($movement->getRawOriginal('status'));
            $changed = array_diff(array_keys($movement->getDirty()), self::CANCELLATION_FIELDS);

            if ($original === PaymentStatus::CANCELLED || $changed !== []) {
                throw new CashException(
                    'El movimiento de caja no puede modificarse; solo puede anularse.',
                    422,
                    'CASH_MOVEMENT_NOT_CANCELLABLE'
                );
            }
        });

        static::deleting(function () {
            throw new CashException('Los movimientos de caja no se eliminan; deben anularse.', 422, 'CASH_MOVEMENT_NOT_CANCELLABLE');
        });
    }

    public function scopeRegistered(Builder $query): Builder
    {
        return $query->where('status', PaymentStatus::REGISTERED);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(CashSession::class, 'cash_session_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by')->withTrashed();
    }

    public function auditContext(): array
    {
        return ['cash_session_id' => $this->cash_session_id];
    }
}
