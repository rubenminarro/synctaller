<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\CardSettlementStatus;
use App\Traits\Auditable;
use App\Traits\HasPendingApproval;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Liquidación de tarjeta de una procesadora (CON-02b, reglas 6.49, reglas 9 a 12 del diseño de CON-02): su
 * factura-liquidación, la cuenta y la fecha en que llegó el neto, y una línea (`PaymentSettlement`) por cada cobro con
 * su comisión y sus retenciones. Los totales los calcula el backend. No cambia los cobros ni el saldo de las facturas.
 * No se edita: se anula y se carga de nuevo.
 */
class CardSettlement extends Model
{
    use Auditable, HasPendingApproval;

    protected $fillable = [
        'card_processor_id',
        'bank_account_id',
        'document_number',
        'open_document_number',
        'stamp_number',
        'document_date',
        'credited_on',
        'gross_amount',
        'commission_amount',
        'commission_vat_amount',
        'vat_withholding_amount',
        'income_withholding_amount',
        'expected_net_amount',
        'credited_amount',
        'difference_amount',
        'difference_reason',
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
            'status' => CardSettlementStatus::class,
            'document_date' => 'date',
            'credited_on' => 'date',
            'gross_amount' => 'decimal:2',
            'commission_amount' => 'decimal:2',
            'commission_vat_amount' => 'decimal:2',
            'vat_withholding_amount' => 'decimal:2',
            'income_withholding_amount' => 'decimal:2',
            'expected_net_amount' => 'decimal:2',
            'credited_amount' => 'decimal:2',
            'difference_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(CardProcessor::class, 'card_processor_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /**
     * Una línea por cobro: la acreditación de ese cobro.
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PaymentSettlement::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(CardSettlementDocument::class);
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
