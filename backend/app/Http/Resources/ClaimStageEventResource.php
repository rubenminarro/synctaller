<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Etapa del siniestro (SIN-02). Duración en días enteros, calculada por la API.
 */
class ClaimStageEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = fn ($u) => $u === null ? null : ['id' => $u->id, 'name' => trim("{$u->first_name} {$u->last_name}")];

        return [
            'id' => $this->id,
            'claim_id' => $this->claim_id,
            'stage' => ['value' => $this->stage->value, 'label' => $this->stage->label()],
            'started_at' => $this->started_at,
            'ended_at' => $this->ended_at,
            'end_reason' => $this->end_reason === null ? null : ['value' => $this->end_reason->value, 'label' => $this->end_reason->label()],
            'is_open' => $this->isOpen(),
            'days' => (int) $this->started_at->copy()->startOfDay()->diffInDays(($this->ended_at ?? now())->copy()->startOfDay()),
            'assigned_to' => $this->whenLoaded('assignee', fn () => $user($this->assignee)),
            'waiting_on' => $this->waiting_on === null ? null : ['value' => $this->waiting_on->value, 'label' => $this->waiting_on->label()],
            'next_follow_up_date' => $this->next_follow_up_date?->toDateString(),
            'follow_up_overdue' => $this->followUpOverdue(),
            'notes' => $this->notes,
            'started_by' => $this->whenLoaded('starter', fn () => $user($this->starter)),
            'ended_by' => $this->whenLoaded('ender', fn () => $user($this->ender)),
            'documents' => $this->whenLoaded('documents', fn () => $this->documents->map(fn ($d) => [
                'id' => $d->id,
                'type' => ['value' => $d->type->value, 'label' => $d->type->label()],
                'original_name' => $d->original_name,
                'deleted' => $d->deleted_at !== null,
            ])->values()),
        ];
    }
}
