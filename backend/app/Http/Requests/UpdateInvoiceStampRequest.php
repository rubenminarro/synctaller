<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Solo vigencia, número final (FAC-02) y estado: el número de timbrado y la numeración no se editan.
 */
class UpdateInvoiceStampRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'valid_until' => ['sometimes', 'date_format:Y-m-d'],
            'last_number' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:9999999'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'valid_until' => [
                'date_format' => 'El fin de vigencia debe tener el formato AAAA-MM-DD.',
            ],
            'last_number' => [
                'integer' => 'El número final debe ser un número entero.',
                'min' => 'El número final debe ser al menos 1.',
                'max' => 'El número final no puede superar 9999999.',
            ],
            'is_active' => [
                'boolean' => 'El campo activo debe ser verdadero o falso.',
            ],
        ];
    }
}
