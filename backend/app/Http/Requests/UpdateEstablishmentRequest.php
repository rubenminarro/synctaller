<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * El código no se edita (FAC-08): el timbrado y las facturas lo referencian por ese valor.
 */
class UpdateEstablishmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['prohibited'],
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'address' => ['sometimes', 'required', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.prohibited' => 'El código del establecimiento no se puede cambiar.',
            'name' => [
                'string' => 'El nombre debe ser texto.',
                'max' => 'El nombre no puede superar los 120 caracteres.',
            ],
            'address' => [
                'required' => 'La dirección del establecimiento es obligatoria.',
                'string' => 'La dirección debe ser texto.',
                'max' => 'La dirección no puede superar los 255 caracteres.',
            ],
            'city' => [
                'string' => 'La ciudad debe ser texto.',
                'max' => 'La ciudad no puede superar los 120 caracteres.',
            ],
        ];
    }
}
