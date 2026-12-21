<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Crédito que el extracto muestra y el sistema no tiene (CON-04, regla 7): una transferencia sin identificar, un
 * depósito de efectivo, un interés. Informativa: no crea cobros ni saldos a favor (C4-D05, Fase 2B).
 */
class BankReconciliationUnregisteredLine extends Model
{
    use Auditable;

    protected $fillable = [
        'bank_reconciliation_id',
        'statement_date',
        'amount',
        'description',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'statement_date' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(BankReconciliation::class, 'bank_reconciliation_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
