<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Página del historial de la factura (FAC-06). El tamaño de página es fijo (25).
 */
class IndexInvoiceHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }

    public function messages(): array
    {
        return [
            'page' => [
                'integer' => 'La página debe ser un número entero.',
                'min' => 'La página debe ser al menos 1.',
                'max' => 'La página no es válida.',
            ],
        ];
    }
}
