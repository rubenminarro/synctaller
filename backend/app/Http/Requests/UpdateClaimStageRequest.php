<?php

namespace App\Http\Requests;

use App\Enums\ClaimStageWaitingOn;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Edición de la etapa abierta (SIN-02, regla 6): la etapa y el inicio no cambian.
 */
class UpdateClaimStageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stage' => ['prohibited'],
            'started_at' => ['prohibited'],
            'assigned_to' => ['sometimes', 'required', 'integer', ClaimStageRules::assignee()],
            'waiting_on' => ['sometimes', 'nullable', Rule::enum(ClaimStageWaitingOn::class)],
            'next_follow_up_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'document_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
            'document_ids.*' => ['integer', 'distinct'],
        ];
    }

    public function messages(): array
    {
        return [
            ...ClaimStageRules::MESSAGES,
            'stage.prohibited' => 'La etapa no se cambia: registre una etapa nueva.',
            'started_at.prohibited' => 'El inicio de la etapa no se cambia.',
            'assigned_to.required' => 'Indique el responsable.',
        ];
    }
}
