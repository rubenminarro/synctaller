<?php

namespace App\Http\Requests;

use App\Enums\TaxRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Factura de anticipo de una OT (COB-08, regla 17): cliente, importe con IVA incluido, tasa de IVA (por defecto la del
 * taller, P-2) y descripción opcional.
 */
class StoreAdvanceInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')],
            'amount' => ['required', 'integer', 'min:1', 'max:99999999999'],
            'tax_rate' => ['nullable', 'integer', Rule::in(TaxRate::values())],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'client_id.required' => 'Indique el cliente del anticipo.',
            'client_id.integer' => 'El cliente no es válido.',
            'client_id.exists' => 'El cliente no existe.',
            'amount.required' => 'Indique el importe del anticipo.',
            'amount.integer' => 'El importe debe ser un número entero de guaraníes.',
            'amount.min' => 'El importe debe ser mayor a cero.',
            'amount.max' => 'El importe es demasiado grande.',
            'tax_rate.integer' => 'La tasa de IVA no es válida.',
            'tax_rate.in' => 'La tasa de IVA debe ser 0, 5 o 10.',
            'description.string' => 'La descripción debe ser texto.',
            'description.max' => 'La descripción no puede superar los 255 caracteres.',
        ];
    }
}
