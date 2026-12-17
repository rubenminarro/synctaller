<?php

namespace App\Http\Requests;

use App\Enums\ClaimStage;
use App\Enums\ClaimStageWaitingOn;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Alta de una etapa del siniestro (SIN-02, reglas 2 a 4): la etapa "Otra" exige notas.
 */
class StoreClaimStageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stage' => ['required', Rule::enum(ClaimStage::class)],
            'started_at' => ['nullable', 'date'],
            'assigned_to' => ['nullable', 'integer', ClaimStageRules::assignee()],
            'waiting_on' => ['nullable', Rule::enum(ClaimStageWaitingOn::class)],
            'next_follow_up_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'notes' => ['required_if:stage,'.ClaimStage::OTHER->value, 'nullable', 'string', 'max:5000'],
            'document_ids' => ['nullable', 'array', 'max:50'],
            'document_ids.*' => ['integer', 'distinct'],
        ];
    }

    public function messages(): array
    {
        return [
            ...ClaimStageRules::MESSAGES,
            'stage.required' => 'Indique la etapa.',
            'stage.enum' => 'La etapa no es válida.',
            'started_at.date' => 'El inicio de la etapa no es una fecha válida.',
            'notes.required_if' => 'Las notas son obligatorias en la etapa "Otra".',
        ];
    }
}
