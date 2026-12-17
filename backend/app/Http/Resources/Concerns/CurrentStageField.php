<?php

namespace App\Http\Resources\Concerns;

/**
 * Etapa abierta del siniestro (SIN-02, sección 6): solo si el controlador cargó `openStage`, que lo hace con
 * `claim-stages.index`.
 */
trait CurrentStageField
{
    protected function currentStageField(): array
    {
        if (! $this->relationLoaded('openStage')) {
            return [];
        }

        $stage = $this->openStage;

        return [
            'current_stage' => $stage === null ? null : [
                'id' => $stage->id,
                'stage' => ['value' => $stage->stage->value, 'label' => $stage->stage->label()],
                'started_at' => $stage->started_at,
                'assigned_to' => $stage->relationLoaded('assignee') && $stage->assignee !== null
                    ? ['id' => $stage->assignee->id, 'name' => trim("{$stage->assignee->first_name} {$stage->assignee->last_name}")]
                    : null,
                'next_follow_up_date' => $stage->next_follow_up_date?->toDateString(),
                'follow_up_overdue' => $stage->followUpOverdue(),
            ],
        ];
    }
}
