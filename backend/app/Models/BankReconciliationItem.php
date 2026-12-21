<?php

namespace App\Models;

use App\Enums\ReconciliationMovementType;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un movimiento del sistema marcado en una conciliación (CON-04, reglas 4 a 6): apunta a exactamente uno de los tres
 * tipos y copia su importe y su fecha de acreditación al marcarlo. `open_movement_key` lo ocupa mientras la
 * conciliación está vigente (regla 5). Desmarcar borra la fila; la auditoría lo registra.
 */
class BankReconciliationItem extends Model
{
    use Auditable;

    protected $fillable = [
        'bank_reconciliation_id',
        'payment_settlement_id',
        'card_settlement_id',
        'payment_batch_settlement_id',
        'open_movement_key',
        'amount',
        'credited_on',
        'statement_date',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'credited_on' => 'date',
            'statement_date' => 'date',
        ];
    }

    public function movementType(): ReconciliationMovementType
    {
        return match (true) {
            $this->payment_settlement_id !== null => ReconciliationMovementType::PAYMENT_SETTLEMENT,
            $this->card_settlement_id !== null => ReconciliationMovementType::CARD_SETTLEMENT,
            default => ReconciliationMovementType::PAYMENT_BATCH_SETTLEMENT,
        };
    }

    public function movementId(): int
    {
        return (int) $this->{$this->movementType()->itemColumn()};
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(BankReconciliation::class, 'bank_reconciliation_id');
    }

    public function paymentSettlement(): BelongsTo
    {
        return $this->belongsTo(PaymentSettlement::class);
    }

    public function cardSettlement(): BelongsTo
    {
        return $this->belongsTo(CardSettlement::class);
    }

    public function paymentBatchSettlement(): BelongsTo
    {
        return $this->belongsTo(PaymentBatchSettlement::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
