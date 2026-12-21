<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\PaymentSettlementStatus;
use App\Traits\Auditable;
use App\Traits\HasPendingApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Acreditación de un lote de pago (CON-03, regla 11 del diseño): la transferencia llegó (o no) a una cuenta del taller
 * como un solo movimiento. Cada cobro del lote recibe su fila de `payment_settlements` (`lines`), con el importe del
 * cobro y diferencia 0: la diferencia y los gastos bancarios quedan en esta cabecera. No se edita: se anula y se carga
 * de nuevo.
 */
class PaymentBatchSettlement extends Model
{
    use Auditable, HasPendingApproval;

    protected $fillable = [
        'payment_batch_id',
        'open_payment_batch_id',
        'status',
        'bank_account_id',
        'credited_on',
        'credited_amount',
        'bank_charges',
        'difference_amount',
        'difference_reason',
        'rejection_reason',
        'notes',
        'created_by',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'cancellation_reason_code',
    ];

    protected function casts(): array
    {
        return [
            'status' => PaymentSettlementStatus::class,
            'credited_on' => 'date',
            'credited_amount' => 'decimal:2',
            'bank_charges' => 'decimal:2',
            'difference_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    /**
     * Las que ocupan el lote: todas menos las anuladas.
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', '!=', PaymentSettlementStatus::CANCELLED);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PaymentBatch::class, 'payment_batch_id');
    }

    /**
     * Una fila por cobro del lote: la acreditación de ese cobro.
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PaymentSettlement::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /**
     * La marca de la conciliación vigente (abierta o cerrada) que concilió este movimiento, o null (CON-04, regla 5).
     */
    public function reconciliationItem(): HasOne
    {
        return $this->hasOne(BankReconciliationItem::class)->whereNotNull('open_movement_key');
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
