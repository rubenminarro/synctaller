<?php

namespace App\Http\Requests;

use App\Enums\InvoiceStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Listado de facturas de anticipo (COB-08, regla 24): búsqueda por número, cliente u OT, y filtros por estado, cliente,
 * OT y si ya se descontaron en una factura final vigente.
 */
class IndexAdvanceInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(InvoiceStatus::class)],
            'client_id' => ['nullable', 'integer'],
            'work_order_id' => ['nullable', 'integer'],
            'deducted' => ['nullable', Rule::in(['true', 'false', '1', '0'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'search.string' => 'La búsqueda debe ser texto.',
            'search.max' => 'La búsqueda no puede superar los 100 caracteres.',
            'status' => 'El estado no es válido.',
            'client_id.integer' => 'El cliente no es válido.',
            'work_order_id.integer' => 'La orden de trabajo no es válida.',
            'deducted.in' => 'El filtro de descuento debe ser verdadero o falso.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
            'per_page.min' => 'La cantidad por página debe ser al menos 1.',
            'per_page.max' => 'La cantidad por página no puede superar 100.',
        ];
    }
}
