<?php

namespace App\Http\Requests;

use App\Enums\CashMovementType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Movimiento manual de efectivo (COB-03, regla 13): ingreso, egreso o retiro, con monto y concepto.
 */
class StoreCashMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(CashMovementType::class)],
            // Guaraníes: sin decimales.
            'amount' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'description' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'type.required' => 'El tipo de movimiento es obligatorio.',
            'type.enum' => 'El tipo de movimiento debe ser income, expense o withdrawal.',
            'amount.required' => 'El monto es obligatorio.',
            'amount.integer' => 'El monto debe ser un número entero (guaraníes, sin decimales).',
            'amount.min' => 'El monto debe ser mayor a cero.',
            'amount.max' => 'El monto supera el máximo permitido.',
            'description.required' => 'El concepto es obligatorio.',
            'description.string' => 'El concepto debe ser un texto válido.',
            'description.min' => 'El concepto debe tener al menos 3 caracteres.',
            'description.max' => 'El concepto no debe superar los 255 caracteres.',
        ];
    }
}
