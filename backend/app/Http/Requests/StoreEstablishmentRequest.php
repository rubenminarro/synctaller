<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreEstablishmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'digits:3', 'unique:establishments,code'],
            'name' => ['nullable', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function messages(): array
    {
        return [
            'code' => [
                'required' => 'El código del establecimiento es obligatorio.',
                'digits' => 'El código del establecimiento debe tener 3 dígitos (por ejemplo 002).',
                'unique' => 'El establecimiento ya está registrado.',
            ],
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
