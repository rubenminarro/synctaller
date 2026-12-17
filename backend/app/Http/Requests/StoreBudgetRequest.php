<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBudgetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reception_id' => [
                'required',
                Rule::exists('receptions', 'id'),
            ],
            'notes' => [
                'nullable',
                'string',
                'max:500',
                'regex:/^[\pL\pN\s.,;:()\-#@!?]*$/u',
            ],
            // SIN-01: con padre, el presupuesto es complementario (lo valida BudgetService).
            'parent_budget_id' => ['nullable', 'integer', 'exists:budgets,id'],
            'diagnostic_item_ids' => ['nullable', 'array', 'max:50'],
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
            'reception_id' => [
                'required' => 'El ID de recepción es obligatorio.',
                'exists' => 'El ID de recepción no existe en la base de datos.',
            ],
            'notes' => [
                'string' => 'Las notas deben ser una cadena de texto.',
                'max' => 'Las notas no pueden exceder los 500 caracteres.',
                'regex' => 'Las notas solo pueden contener letras, números, espacios y los siguientes caracteres: . , ; : ( ) - # @ ! ?',
            ],
        ];
    }
}
