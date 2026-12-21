<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\PaymentSettlementStatus;
use App\Traits\Auditable;
use App\Traits\HasPendingApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Acreditación de un cobro (CON-02a y CON-02b, reglas de negocio 6.49): si el dinero llegó a una cuenta del taller,
 * cuándo, cuánto y con qué gastos. Es un registro aparte: nunca cambia el cobro ni el saldo de la factura. No se edita:
 * se anula y se carga de nuevo. Un cobro con tarjeta se acredita como línea de una liquidación de la procesadora
 * (`card_settlement_id`), con su comisión y sus retenciones; esa línea solo se anula con la liquidación (Q-3).
 */
class PaymentSettlement extends Model
{
    use Auditable, HasPendingApproval;

    protected $fillable = [
        'payment_id',
        'card_settlement_id',
        'payment_batch_settlement_id',
        'open_payment_id',
        'status',
        'bank_account_id',
        'credited_on',
        'credited_amount',
        'bank_charges',
        'commission_amount',
        'vat_withholding_amount',
        'income_withholding_amount',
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
            'commission_amount' => 'decimal:2',
            'vat_withholding_amount' => 'decimal:2',
            'income_withholding_amount' => 'decimal:2',
            'difference_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    /**
     * Las que ocupan el cobro: todas menos las anuladas.
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', '!=', PaymentSettlementStatus::CANCELLED);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * La liquidación de tarjeta de la línea, o null (transferencia o cheque, o tarjeta rechazada).
     */
    public function cardSettlement(): BelongsTo
    {
        return $this->belongsTo(CardSettlement::class);
    }

    /**
     * La acreditación del lote de pago de la línea (CON-03), o null.
     */
    public function batchSettlement(): BelongsTo
    {
        return $this->belongsTo(PaymentBatchSettlement::class, 'payment_batch_settlement_id');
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
