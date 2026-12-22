<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\PaymentBatchStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentSettlementStatus;
use App\Exceptions\PaymentException;
use App\Traits\Auditable;
use App\Traits\HasPendingApproval;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Lote de pago (CON-03, reglas de negocio 6.50, docs/diseno-con-03.md): una transferencia o un cheque de un pagador que
 * paga dos o más de sus facturas. Cada línea es un cobro común y cada retención, una retención común, marcados con el
 * lote. Desde COB-07, lo que sobra o no se sabe imputar puede quedar como saldo a favor del pagador (y entonces el lote
 * puede tener menos facturas, incluso ninguna). La transferencia es un solo movimiento del banco: se acredita una vez,
 * por el lote. No se edita: se anula entero y se carga de nuevo.
 */
class PaymentBatch extends Model
{
    use Auditable, HasPendingApproval;

    private const CANCELLATION_FIELDS = ['status', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'cancellation_reason_code', 'updated_at'];

    protected $fillable = [
        'code',
        'client_id',
        'method',
        'batch_date',
        'reference',
        'bank',
        'transfer_amount',
        'credit_remainder_amount',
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
            'method' => PaymentMethod::class,
            'status' => PaymentBatchStatus::class,
            'batch_date' => 'date',
            'transfer_amount' => 'decimal:2',
            'credit_remainder_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $batch) {
            $original = PaymentBatchStatus::from($batch->getRawOriginal('status'));
            $changed = array_diff(array_keys($batch->getDirty()), self::CANCELLATION_FIELDS);

            if ($original === PaymentBatchStatus::CANCELLED || $changed !== []) {
                self::immutable();
            }
        });

        static::deleting(fn () => self::immutable());
    }

    public static function immutable(): never
    {
        throw new PaymentException(
            'Un lote de pago registrado no se modifica ni se elimina; solo puede anularse entero.',
            409,
            'PAYMENT_NOT_EDITABLE'
        );
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function withholdings(): HasMany
    {
        return $this->hasMany(InvoiceWithholding::class);
    }

    /**
     * Acreditaciones del lote, también las anuladas.
     */
    public function settlements(): HasMany
    {
        return $this->hasMany(PaymentBatchSettlement::class);
    }

    /**
     * La acreditación vigente (no anulada), o null: el lote está pendiente de acreditar.
     */
    public function settlement(): HasOne
    {
        return $this->hasOne(PaymentBatchSettlement::class)
            ->where('status', '!=', PaymentSettlementStatus::CANCELLED)
            ->latestOfMany();
    }

    /**
     * El saldo a favor del remanente de la transferencia (COB-07, regla 4), o null.
     */
    public function clientCredit(): HasOne
    {
        return $this->hasOne(ClientCredit::class)->latestOfMany();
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
