<?php

namespace App\Models;

use App\Enums\ClientDecisionChannel;
use App\Enums\InsurerAuthorizationResult;
use App\Enums\InsurerAuthorizationStatus;
use App\Enums\WorkOrderStatus;
use App\Exceptions\InsurerAuthorizationException;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Autorización de la aseguradora sobre un presupuesto (M6), versionada. Inmutable:
 * solo se registra su sustitución por otra versión o su invalidación.
 */
class InsurerAuthorization extends Model
{
    use Auditable;

    /** Lo único que cambia después de registrarla. */
    private const MUTABLE = ['status', 'superseded_by_id', 'superseded_at', 'invalidated_at', 'invalidation_reason', 'updated_at'];

    protected $fillable = [
        'budget_id',
        'claim_id',
        'version',
        'status',
        'result',
        'authorization_number',
        'decided_at',
        'valid_until',
        'channel',
        'adjuster_name',
        'authorized_total',
        'notes',
        'registered_by',
        'superseded_by_id',
        'superseded_at',
        'invalidated_at',
        'invalidation_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => InsurerAuthorizationStatus::class,
            'result' => InsurerAuthorizationResult::class,
            'channel' => ClientDecisionChannel::class,
            'decided_at' => 'date',
            'valid_until' => 'date',
            'authorized_total' => 'decimal:2',
            'superseded_at' => 'datetime',
            'invalidated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $authorization) {
            $changesContent = array_diff(array_keys($authorization->getDirty()), self::MUTABLE) !== [];
            $wasClosed = $authorization->getOriginal('status') !== InsurerAuthorizationStatus::CURRENT;

            if ($changesContent || $wasClosed) {
                self::immutable();
            }
        });

        static::deleting(fn () => self::immutable());
    }

    public static function immutable(): never
    {
        throw new InsurerAuthorizationException(
            'Una autorización registrada no se modifica: registre una nueva versión.',
            409,
            'INSURER_AUTHORIZATION_IMMUTABLE'
        );
    }

    /**
     * Días antes del vencimiento en que se avisa "Vence en N días" (SIN-03, regla 6).
     */
    public const EXPIRY_WARNING_DAYS = 7;

    /**
     * La vigencia importa mientras la autorización es la vigente, tiene fecha y ninguna OT del presupuesto empezó
     * (SIN-03, regla 5). Usa la relación budget.workOrder.
     */
    public function expiryMatters(): bool
    {
        if ($this->status !== InsurerAuthorizationStatus::CURRENT || $this->valid_until === null) {
            return false;
        }

        $workOrder = $this->budget?->workOrder;

        return $workOrder === null || in_array($workOrder->status, [WorkOrderStatus::PENDING, WorkOrderStatus::CANCELLED], true);
    }

    /**
     * Días que faltan para el vencimiento (negativo si ya venció), con la fecha del taller; null si no importa.
     */
    public function daysToExpiry(): ?int
    {
        return $this->expiryMatters() ? (int) today()->diffInDays($this->valid_until->copy()->startOfDay(), false) : null;
    }

    /**
     * Vencida (regla 4): solo se señala, nunca bloquea (P-1).
     */
    public function isExpired(): bool
    {
        $days = $this->daysToExpiry();

        return $days !== null && $days < 0;
    }

    public function expiresSoon(): bool
    {
        $days = $this->daysToExpiry();

        return $days !== null && $days >= 0 && $days <= self::EXPIRY_WARNING_DAYS;
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class)->withTrashed();
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(Claim::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InsurerAuthorizationItem::class)->orderBy('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ClaimDocument::class);
    }

    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by')->withTrashed();
    }
}
