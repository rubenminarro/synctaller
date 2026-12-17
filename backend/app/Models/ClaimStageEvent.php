<?php

namespace App\Models;

use App\Enums\ClaimStage;
use App\Enums\ClaimStageEndReason;
use App\Enums\ClaimStageWaitingOn;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Etapa operativa de un siniestro (SIN-02, docs/diseno-sin-02.md). Abierta mientras `ended_at` está vacío; como máximo
 * una por siniestro (ClaimStageService). No cambia el estado del siniestro.
 */
class ClaimStageEvent extends Model
{
    use Auditable;

    protected $fillable = [
        'claim_id',
        'stage',
        'started_at',
        'ended_at',
        'end_reason',
        'assigned_to',
        'waiting_on',
        'next_follow_up_date',
        'notes',
        'started_by',
        'ended_by',
    ];

    protected $casts = [
        'stage' => ClaimStage::class,
        'end_reason' => ClaimStageEndReason::class,
        'waiting_on' => ClaimStageWaitingOn::class,
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'next_follow_up_date' => 'date',
    ];

    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }

    /**
     * El próximo seguimiento de la etapa abierta ya pasó (regla 12).
     */
    public function followUpOverdue(): bool
    {
        return $this->isOpen()
            && $this->next_follow_up_date !== null
            && $this->next_follow_up_date->toDateString() < today()->toDateString();
    }

    /**
     * Cierre automático de la etapa abierta (regla 7), en la transacción del cambio de estado del siniestro.
     */
    public static function closeOpenFor(int $claimId, ClaimStageEndReason $reason): void
    {
        self::where('claim_id', $claimId)->whereNull('ended_at')->get()
            ->each(fn (self $event) => $event->update(['ended_at' => now(), 'end_reason' => $reason, 'ended_by' => null]));
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(Claim::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function ender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }

    public function documents(): BelongsToMany
    {
        return $this->belongsToMany(ClaimDocument::class, 'claim_stage_event_documents')->withTimestamps()->withTrashed();
    }
}
