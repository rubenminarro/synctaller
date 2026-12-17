<?php

namespace App\Http\Requests;

use App\Enums\ClientDecisionChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Envío del presupuesto a la aseguradora (SIN-01, docs/diseno-sin-01.md, reglas 7 a 9): fecha y medio opcional. El
 * estado, el siniestro, los ítems y la corrección los valida BudgetService.
 */
class RegisterBudgetInsurerSendRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sent_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'channel' => ['nullable', Rule::enum(ClientDecisionChannel::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'sent_at.required' => 'La fecha de envío es obligatoria.',
            'sent_at.date_format' => 'La fecha de envío no es válida.',
            'sent_at.before_or_equal' => 'La fecha de envío no puede ser futura.',
            'channel.enum' => 'El medio de envío no es válido.',
        ];
    }
}
