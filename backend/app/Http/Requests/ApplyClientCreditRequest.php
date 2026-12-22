<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Aplicación de un saldo a favor a una factura (COB-07, reglas 6 y 7). Que la factura sea del titular, esté emitida y
 * tenga saldo, y los límites del importe, los comprueba el servicio. Importes en guaraníes enteros.
 */
class ApplyClientCreditRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'invoice_id' => ['required', 'integer', 'exists:invoices,id'],
            'amount' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'application_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'invoice_id.required' => 'Elija la factura a la que se aplica el saldo.',
            'invoice_id.integer' => 'La factura no es válida.',
            'invoice_id.exists' => 'La factura no existe.',
            'amount.required' => 'El importe es obligatorio.',
            'amount.integer' => 'El importe debe ser un número entero, sin decimales.',
            'amount.min' => 'El importe debe ser mayor que cero.',
            'amount.max' => 'El importe es demasiado grande.',
            'application_date.date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            'application_date.before_or_equal' => 'La fecha no puede ser futura.',
            'notes.string' => 'Las notas deben ser texto.',
            'notes.max' => 'Las notas no deben superar los 1000 caracteres.',
        ];
    }
}
