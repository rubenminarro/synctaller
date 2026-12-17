<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Cierre de una sesión de caja (COB-04, regla 17): el efectivo contado y, si difiere del esperado, la justificación.
 * La diferencia la calcula `CashSessionService`, que exige la justificación (D-16).
 */
class CloseCashSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Guaraníes: sin decimales.
            'counted_cash' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'difference_reason' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'counted_cash.required' => 'El efectivo contado es obligatorio.',
            'counted_cash.integer' => 'El efectivo contado debe ser un número entero (guaraníes, sin decimales).',
            'counted_cash.min' => 'El efectivo contado no puede ser negativo.',
            'counted_cash.max' => 'El efectivo contado supera el máximo permitido.',
            'difference_reason.string' => 'La justificación debe ser un texto válido.',
            'difference_reason.max' => 'La justificación no debe superar los 1000 caracteres.',
        ];
    }
}
