<?php

namespace App\Models;

use App\Enums\ClaimRequirementStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Marca de un requisito de la aseguradora en un siniestro (SIN-03, regla 14): cumplido o no corresponde. Volver a
 * pendiente borra la fila (queda en la auditoría).
 */
class ClaimRequirementCheck extends Model
{
    use Auditable;

    protected $fillable = [
        'claim_id',
        'insurer_requirement_id',
        'status',
        'notes',
        'claim_document_id',
        'checked_by',
        'checked_at',
    ];

    protected $casts = [
        'status' => ClaimRequirementStatus::class,
        'checked_at' => 'datetime',
    ];

    public function claim(): BelongsTo
    {
        return $this->belongsTo(Claim::class);
    }

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(InsurerRequirement::class, 'insurer_requirement_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(ClaimDocument::class, 'claim_document_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by')->withTrashed();
    }
}
