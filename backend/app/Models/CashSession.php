<?php

namespace App\Models;

use App\Enums\CashSessionStatus;
use App\Exceptions\CashException;
use App\Traits\Auditable;
use App\Traits\HasPendingApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Sesión de una caja (COB-02 a COB-04, reglas 6.41): se abre con un saldo inicial, recibe cobros, pagos a proveedores
 * y movimientos manuales, y se cierra con el arqueo. Es de la caja, no de la persona: la opera cualquier autorizado.
 * Una sesión cerrada no cambia ni se reabre; las sesiones no se eliminan.
 */
class CashSession extends Model
{
    use Auditable, HasPendingApproval;

    protected $fillable = [
        'cash_register_id',
        'status',
        'open_register_id',
        'opening_amount',
        'opened_by',
        'opened_at',
        'expected_cash',
        'counted_cash',
        'difference',
        'difference_reason',
        'closed_by',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => CashSessionStatus::class,
            'opening_amount' => 'decimal:2',
            'expected_cash' => 'decimal:2',
            'counted_cash' => 'decimal:2',
            'difference' => 'decimal:2',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (CashSession $session) {
            if ($session->getRawOriginal('status') === CashSessionStatus::CLOSED->value) {
                throw new CashException('La sesión de caja ya está cerrada: no se modifica ni se reabre.', 409, 'CASH_SESSION_NOT_OPEN');
            }
        });

        static::deleting(function () {
            throw new CashException('Las sesiones de caja no se eliminan.', 409, 'CASH_SESSION_NOT_OPEN');
        });
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', CashSessionStatus::OPEN);
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(CashRegister::class, 'cash_register_id');
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by')->withTrashed();
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by')->withTrashed();
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function supplierPayments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function auditContext(): array
    {
        return ['cash_register_id' => $this->cash_register_id];
    }

    /**
     * La caja y el día de apertura, para los avisos y las solicitudes de SEG-04: «Caja mostrador del 16/12/2026».
     */
    public function label(): string
    {
        return "{$this->register?->name} del {$this->opened_at?->format('d/m/Y')}";
    }
}
