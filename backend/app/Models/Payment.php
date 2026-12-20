<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\PaymentMethod;
use App\Enums\PaymentSettlementStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentException;
use App\Traits\Auditable;
use App\Traits\HasPendingApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Pago contra una factura emitida. No se edita ni se elimina: se anula.
 */
class Payment extends Model
{
    use Auditable, HasPendingApproval;

    /**
     * Campos que pueden cambiar una vez registrado (solo la anulación).
     */
    private const CANCELLATION_FIELDS = ['status', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'cancellation_reason_code', 'cancel_cash_session_id', 'updated_at'];

    protected $fillable = [
        'invoice_id',
        'payment_batch_id',
        'receipt_sequence',
        'receipt_number',
        'payment_date',
        'amount',
        'amount_received',
        'change_amount',
        'method',
        'reference',
        'bank',
        'notes',
        'status',
        'created_by',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'cancellation_reason_code',
        'cash_session_id',
        'cancel_cash_session_id',
    ];

    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'status' => PaymentStatus::class,
            'payment_date' => 'date',
            'amount' => 'decimal:2',
            'amount_received' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Payment $payment) {
            $original = PaymentStatus::from($payment->getRawOriginal('status'));
            $changed = array_diff(array_keys($payment->getDirty()), self::CANCELLATION_FIELDS);

            if ($original === PaymentStatus::CANCELLED || $changed !== []) {
                throw new PaymentException(
                    'El pago registrado no puede modificarse; solo puede anularse.',
                    409,
                    'PAYMENT_NOT_EDITABLE'
                );
            }
        });

        static::deleting(function () {
            throw new PaymentException(
                'Los pagos no se eliminan; deben anularse.',
                409,
                'PAYMENT_NOT_EDITABLE'
            );
        });
    }

    public function scopeRegistered(Builder $query): Builder
    {
        return $query->where('status', PaymentStatus::REGISTERED);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * El lote de pago del cobro (CON-03), o null: un cobro de un lote no se anula ni se acredita suelto (reglas 10 y 12).
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(PaymentBatch::class, 'payment_batch_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Sesión de caja del registro y de la anulación (COB-03, regla 15): ninguna cambia después.
     */
    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }

    public function cancelCashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class, 'cancel_cash_session_id');
    }

    /**
     * Acreditaciones del cobro (CON-02a), también las anuladas.
     */
    public function settlements(): HasMany
    {
        return $this->hasMany(PaymentSettlement::class);
    }

    /**
     * La acreditación vigente (no anulada), o null: el cobro está pendiente de acreditar.
     */
    public function settlement(): HasOne
    {
        return $this->hasOne(PaymentSettlement::class)
            ->where('status', '!=', PaymentSettlementStatus::CANCELLED)
            ->latestOfMany();
    }

    /**
     * ¿Se acredita? Transferencia, cheque y tarjeta; el efectivo va a la caja (CON-02, regla 1).
     */
    public function isSettleable(): bool
    {
        return $this->method !== PaymentMethod::CASH;
    }

    /**
     * Cobros registrados que se acreditan y no tienen una acreditación vigente (regla 2).
     */
    public function scopePendingSettlement(Builder $query): Builder
    {
        return $query->registered()
            ->where('method', '!=', PaymentMethod::CASH)
            ->whereDoesntHave('settlements', fn (Builder $settlements) => $settlements->open());
    }
}
