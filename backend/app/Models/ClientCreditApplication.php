<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\PaymentStatus;
use App\Exceptions\ClientCreditException;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aplicación de un saldo a favor a una factura (COB-07, reglas 6 a 8): una constancia (C2-D02) que baja el saldo de la
 * factura sin caja, sin recibo y sin acreditación bancaria. No es un cobro. No se edita: se anula.
 */
class ClientCreditApplication extends Model
{
    use Auditable;

    private const CANCELLATION_FIELDS = ['status', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'cancellation_reason_code', 'updated_at'];

    protected $fillable = [
        'code',
        'client_credit_id',
        'invoice_id',
        'application_date',
        'amount',
        'notes',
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
            'status' => PaymentStatus::class,
            'application_date' => 'date',
            'amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $application) {
            $original = PaymentStatus::from($application->getRawOriginal('status'));
            $changed = array_diff(array_keys($application->getDirty()), self::CANCELLATION_FIELDS);

            if ($original === PaymentStatus::CANCELLED || $changed !== []) {
                self::immutable();
            }
        });

        static::deleting(fn () => self::immutable());
    }

    public static function immutable(): never
    {
        throw new ClientCreditException(
            'Una aplicación de saldo a favor no se modifica ni se elimina: se anula.',
            409,
            'CLIENT_CREDIT_NOT_EDITABLE'
        );
    }

    public function scopeRegistered(Builder $query): Builder
    {
        return $query->where('status', PaymentStatus::REGISTERED);
    }

    public function credit(): BelongsTo
    {
        return $this->belongsTo(ClientCredit::class, 'client_credit_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
