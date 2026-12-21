<?php

namespace App\Models;

use App\Enums\BankReconciliationStatus;
use App\Enums\CancellationReasonCode;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Conciliación de una cuenta del taller contra un extracto (CON-04, reglas de negocio 6.51, docs/diseno-con-04.md):
 * el período del extracto, los movimientos del sistema que se encontraron en él (`items`), los créditos del extracto
 * que el sistema no tiene (`unregisteredLines`) y el extracto adjunto. Abierta mientras se puntea; al cerrarla guarda
 * sus totales y no cambia más. Nada se reabre: se anula y se hace de nuevo. No toca cobros, acreditaciones ni saldos.
 */
class BankReconciliation extends Model
{
    use Auditable;

    protected $fillable = [
        'bank_account_id',
        'period_start',
        'period_end',
        'statement_reference',
        'status',
        'open_bank_account_id',
        'reconciled_amount',
        'unreconciled_amount',
        'unregistered_amount',
        'reconciled_count',
        'unreconciled_count',
        'notes',
        'closed_at',
        'closed_by',
        'created_by',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'cancellation_reason_code',
    ];

    protected function casts(): array
    {
        return [
            'status' => BankReconciliationStatus::class,
            'period_start' => 'date',
            'period_end' => 'date',
            'reconciled_amount' => 'decimal:2',
            'unreconciled_amount' => 'decimal:2',
            'unregistered_amount' => 'decimal:2',
            'reconciled_count' => 'integer',
            'unreconciled_count' => 'integer',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    /**
     * Las vigentes: abiertas o cerradas (reglas 5 y 10).
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('status', '!=', BankReconciliationStatus::CANCELLED);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BankReconciliationItem::class);
    }

    public function unregisteredLines(): HasMany
    {
        return $this->hasMany(BankReconciliationUnregisteredLine::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(BankReconciliationDocument::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
