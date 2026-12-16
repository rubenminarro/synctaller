<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Apertura de una sesión de caja (COB-02, regla 6): la caja y el saldo inicial en efectivo, libre (P-3).
 */
class OpenCashSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cash_register_id' => ['required', 'integer', 'exists:cash_registers,id'],
            // Guaraníes: sin decimales.
            'opening_amount' => ['required', 'integer', 'min:0', 'max:999999999999'],
        ];
    }

    public function messages(): array
    {
        return [
            'cash_register_id.required' => 'La caja es obligatoria.',
            'cash_register_id.integer' => 'La caja elegida no es válida.',
            'cash_register_id.exists' => 'La caja elegida no existe.',
            'opening_amount.required' => 'El saldo inicial es obligatorio.',
            'opening_amount.integer' => 'El saldo inicial debe ser un número entero (guaraníes, sin decimales).',
            'opening_amount.min' => 'El saldo inicial no puede ser negativo.',
            'opening_amount.max' => 'El saldo inicial supera el máximo permitido.',
        ];
    }
}
