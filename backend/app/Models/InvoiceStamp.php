<?php

namespace App\Models;

use App\Traits\Auditable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Timbrado: autoriza la numeración de un establecimiento y punto de
 * expedición durante su vigencia.
 */
class InvoiceStamp extends Model
{
    use Auditable;

    public const MAX_NUMBER = 9999999;

    protected $fillable = [
        'stamp_number',
        'establishment',
        'expedition_point',
        'first_number',
        'last_number',
        'valid_from',
        'valid_until',
        'next_number',
        'is_active',
        'expiry_alerted_at',
        'usage_alerted_at',
    ];

    protected function casts(): array
    {
        return [
            'valid_from' => 'date',
            'valid_until' => 'date',
            'first_number' => 'integer',
            'last_number' => 'integer',
            'next_number' => 'integer',
            'is_active' => 'boolean',
            'expiry_alerted_at' => 'datetime',
            'usage_alerted_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeValidOn(Builder $query, CarbonInterface $date): Builder
    {
        return $query->whereDate('valid_from', '<=', $date)->whereDate('valid_until', '>=', $date);
    }

    public function isValidOn(CarbonInterface $date): bool
    {
        return $this->valid_from->lte($date->copy()->startOfDay())
            && $this->valid_until->gte($date->copy()->startOfDay());
    }

    public function formatNumber(int $sequence): string
    {
        return sprintf('%s-%s-%07d', $this->establishment, $this->expedition_point, $sequence);
    }

    /**
     * Último número que puede usar: el final autorizado o, sin él, el tope de la numeración (FAC-02).
     */
    public function maxNumber(): int
    {
        return $this->last_number ?? self::MAX_NUMBER;
    }

    public function isExhausted(): bool
    {
        return $this->next_number > $this->maxNumber();
    }

    /**
     * Último número usado del rango, o `null` si todavía no emitió ninguno.
     */
    public function lastUsedNumber(): ?int
    {
        return $this->next_number > $this->first_number ? $this->next_number - 1 : null;
    }

    /**
     * Números que quedan hasta el final autorizado; `null` sin número final.
     */
    public function availableNumbers(): ?int
    {
        return $this->last_number === null ? null : max(0, $this->last_number - $this->next_number + 1);
    }

    /**
     * Porcentaje usado del rango, con un decimal; `null` sin número final.
     */
    public function usagePercent(): ?float
    {
        if ($this->last_number === null) {
            return null;
        }

        $size = $this->last_number - $this->first_number + 1;

        return $size > 0 ? round(min($this->next_number - $this->first_number, $size) * 100 / $size, 1) : 100.0;
    }

    /**
     * Días que faltan para el fin de vigencia: 0 el último día, negativo si ya venció.
     */
    public function daysToExpiry(?CarbonInterface $date = null): int
    {
        return (int) ($date ?? now())->copy()->startOfDay()->diffInDays($this->valid_until, false);
    }

    /**
     * Activo, vigente y a no más de los días del umbral del taller de su vencimiento (FAC-02).
     */
    public function expiryAlertDue(?CarbonInterface $date = null): bool
    {
        $days = $this->daysToExpiry($date);

        return $this->is_active
            && $this->isValidOn($date ?? now())
            && $days <= (int) config('notifications.invoice_stamp_alert_days', 30);
    }

    /**
     * Activo, con número final y en el porcentaje de uso del umbral del taller o más (FAC-02).
     */
    public function usageAlertDue(): bool
    {
        $usage = $this->usagePercent();

        return $this->is_active
            && $usage !== null
            && $usage >= (int) config('notifications.invoice_stamp_alert_usage_percent', 80);
    }

    /**
     * Establecimiento registrado con el código del timbrado (FAC-08); sin registro, la casa matriz. La columna
     * `establishment` es el código, por eso la relación lleva otro nombre.
     */
    public function establishmentRecord(): BelongsTo
    {
        return $this->belongsTo(Establishment::class, 'establishment', 'code');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
