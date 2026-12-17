<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateBudgetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'notes' => [
                'sometimes',
                'nullable',
                'string',
                'max:500',
                'regex:/^[\pL\pN\s.,;:()\-#@!?]*$/u',
            ],
            // SIN-01: padre e ítems de diagnóstico, solo en borrador (lo valida BudgetService).
            'parent_budget_id' => ['sometimes', 'nullable', 'integer', 'exists:budgets,id'],
            'diagnostic_item_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
            'diagnostic_item_ids.*' => ['integer', 'distinct', 'exists:diagnostic_items,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'parent_budget_id.integer' => 'El presupuesto inicial no es válido.',
            'parent_budget_id.exists' => 'El presupuesto inicial no existe.',
            'diagnostic_item_ids.array' => 'Los ítems de diagnóstico deben ser una lista.',
            'diagnostic_item_ids.max' => 'No se pueden vincular más de 50 ítems de diagnóstico.',
            'diagnostic_item_ids.*.integer' => 'El ítem de diagnóstico no es válido.',
            'diagnostic_item_ids.*.distinct' => 'El ítem de diagnóstico está repetido.',
            'diagnostic_item_ids.*.exists' => 'El ítem de diagnóstico no existe.',
            'notes' => [
                'string' => 'Las notas deben ser una cadena de texto.',
                'max' => 'Las notas no pueden exceder los 500 caracteres.',
                'regex' => 'Las notas solo pueden contener letras, números, espacios y los siguientes caracteres: . , ; : ( ) - # @ ! ?',
            ],
        ];
    }
}
