<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Filtros del tablero de etapas (SIN-02, regla 13).
 */
class ClaimStageBoardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'assigned_to' => ['nullable', 'integer'],
            'insurer_id' => ['nullable', 'integer'],
            'overdue' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'assigned_to.integer' => 'El responsable debe ser un identificador válido.',
            'insurer_id.integer' => 'La aseguradora debe ser un identificador válido.',
            'overdue.boolean' => 'El filtro de atrasados debe ser verdadero o falso.',
        ];
    }
}
