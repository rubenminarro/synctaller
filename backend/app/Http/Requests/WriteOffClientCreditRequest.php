<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Baja administrativa de un saldo a favor (COB-07, regla 15): el motivo es obligatorio (por ejemplo, la resolución que
 * documentó la contadora).
 */
class WriteOffClientCreditRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'El motivo de la baja es obligatorio.',
            'reason.string' => 'El motivo debe ser un texto válido.',
            'reason.min' => 'El motivo debe tener al menos 3 caracteres.',
            'reason.max' => 'El motivo no debe superar los 1000 caracteres.',
        ];
    }
}
