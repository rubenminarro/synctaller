<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Confirmar la acreditación de un cobro por transferencia o cheque (CON-02a, reglas 6.49, regla 5). La diferencia la
 * calcula el backend; su motivo es obligatorio solo si hay diferencia (lo comprueba el servicio).
 */
class ConfirmPaymentSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'credited_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            // Guaraníes: sin decimales.
            'credited_amount' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'bank_charges' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
            'difference_reason' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'bank_account_id.required' => 'La cuenta del taller es obligatoria.',
            'bank_account_id.integer' => 'La cuenta del taller no es válida.',
            'bank_account_id.exists' => 'La cuenta del taller no existe.',
            'credited_on.required' => 'La fecha de acreditación es obligatoria.',
            'credited_on.date_format' => 'La fecha de acreditación debe tener el formato AAAA-MM-DD.',
            'credited_on.before_or_equal' => 'La fecha de acreditación no puede ser futura.',
            'credited_amount.required' => 'El importe acreditado es obligatorio.',
            'credited_amount.integer' => 'El importe acreditado debe ser un número entero, sin decimales.',
            'credited_amount.min' => 'El importe acreditado debe ser mayor que cero.',
            'credited_amount.max' => 'El importe acreditado es demasiado grande.',
            'bank_charges.integer' => 'Los gastos bancarios deben ser un número entero, sin decimales.',
            'bank_charges.min' => 'Los gastos bancarios no pueden ser negativos.',
            'bank_charges.max' => 'Los gastos bancarios son demasiado grandes.',
            'difference_reason.string' => 'El motivo de la diferencia debe ser texto.',
            'difference_reason.max' => 'El motivo de la diferencia no debe superar los 1000 caracteres.',
            'notes.string' => 'Las notas deben ser texto.',
            'notes.max' => 'Las notas no deben superar los 1000 caracteres.',
        ];
    }
}
