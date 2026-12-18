<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Rechazar la acreditación de un cobro: el dinero no llegó (CON-02a, reglas 6.49, regla 7).
 */
class RejectPaymentSettlementRequest extends FormRequest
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
            'reason.required' => 'El motivo del rechazo es obligatorio.',
            'reason.string' => 'El motivo debe ser un texto válido.',
            'reason.min' => 'El motivo debe tener al menos 3 caracteres.',
            'reason.max' => 'El motivo no debe superar los 1000 caracteres.',
        ];
    }
}
