<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Partida del extracto sin registro en el sistema (CON-04, regla 7): fecha, importe y descripción. Informativa.
 */
class StoreBankReconciliationUnregisteredLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'statement_date' => ['required', 'date_format:Y-m-d'],
            // Guaraníes: sin decimales.
            'amount' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'description' => ['required', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'statement_date.required' => 'La fecha en el extracto es obligatoria.',
            'statement_date.date_format' => 'La fecha en el extracto debe tener el formato AAAA-MM-DD.',
            'amount.required' => 'El importe es obligatorio.',
            'amount.integer' => 'El importe debe ser un número entero, sin decimales.',
            'amount.min' => 'El importe debe ser mayor que cero.',
            'amount.max' => 'El importe es demasiado grande.',
            'description.required' => 'La descripción es obligatoria.',
            'description.string' => 'La descripción debe ser texto.',
            'description.max' => 'La descripción no debe superar los 255 caracteres.',
        ];
    }
}
