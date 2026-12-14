<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Rechazo de una solicitud (SEG-04): la nota es obligatoria, con los mismos límites que el motivo de una anulación.
 */
class RejectOperationApprovalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'notes' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'notes' => [
                'required' => 'Indique por qué rechaza la solicitud.',
                'string' => 'La nota debe ser un texto válido.',
                'min' => 'La nota debe tener al menos 3 caracteres.',
                'max' => 'La nota no debe superar los 1000 caracteres.',
            ],
        ];
    }
}
