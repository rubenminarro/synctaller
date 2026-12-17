<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\ClaimStatus;
use App\Enums\ClaimType;
use App\Enums\DeductibleBillingMode;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Siniestro de una recepción (M3). Datos del asegurado y del perito,
 * deducible (nulo = desconocido) y estado sincronizado con la recepción.
 */
class Claim extends Model
{
    use Auditable;

    protected $fillable = [
        'code',
        'reception_id',
        'insurer_id',
        'claim_number',
        'policy_number',
        'claim_type',
        'loss_date',
        'loss_description',
        'insured_client_id',
        'insured_name',
        'insured_document',
        'insured_phone',
        'insured_email',
        'adjuster_name',
        'adjuster_phone',
        'adjuster_email',
        'inspection_scheduled_at',
        'inspected_at',
        'deductible_amount',
        'deductible_billing_mode',
        'deductible_includes_tax',
        'coverage_notes',
        'status',
        'closed_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'cancellation_reason_code',
        'created_by',
    ];

    protected $attributes = [
        'status' => 'open',
    ];

    protected function casts(): array
    {
        return [
            'claim_type' => ClaimType::class,
            'status' => ClaimStatus::class,
            'loss_date' => 'date',
            'inspection_scheduled_at' => 'datetime',
            'inspected_at' => 'datetime',
            'deductible_amount' => 'decimal:2',
            'deductible_billing_mode' => DeductibleBillingMode::class,
            'deductible_includes_tax' => 'boolean',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    public function reception(): BelongsTo
    {
        return $this->belongsTo(Reception::class)->withTrashed();
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class)->withTrashed();
    }

    /**
     * Etapas operativas (SIN-02), la más reciente primero.
     */
    public function stages(): HasMany
    {
        return $this->hasMany(ClaimStageEvent::class)->orderByDesc('started_at')->orderByDesc('id');
    }

    /**
     * Etapa abierta (como máximo una).
     */
    public function openStage(): HasOne
    {
        return $this->hasOne(ClaimStageEvent::class)->whereNull('ended_at');
    }

    /**
     * Marcas de los requisitos de la aseguradora (SIN-03).
     */
    public function requirementChecks(): HasMany
    {
        return $this->hasMany(ClaimRequirementCheck::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ClaimDocument::class)->latest('id');
    }

    public function insuredClient(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'insured_client_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by')->withTrashed();
    }
}
