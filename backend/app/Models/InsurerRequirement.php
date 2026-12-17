<?php

namespace App\Models;

use App\Enums\ClaimStage;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Requisito de una aseguradora para tramitar un siniestro (SIN-03, docs/diseno-sin-03.md, regla 12). Solo informativo:
 * nunca bloquea una operación (D-11).
 */
class InsurerRequirement extends Model
{
    use Auditable;

    protected $fillable = [
        'insurer_id',
        'name',
        'description',
        'stage',
        'sort_order',
        'is_active',
    ];

    protected $attributes = [
        'is_active' => true,
        'sort_order' => 0,
    ];

    protected $casts = [
        'stage' => ClaimStage::class,
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class)->withTrashed();
    }

    public function checks(): HasMany
    {
        return $this->hasMany(ClaimRequirementCheck::class);
    }
}
