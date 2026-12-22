<?php

namespace App\Http\Requests;

use App\Enums\ClientCreditOrigin;
use App\Enums\ClientCreditState;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Listado de saldos a favor (COB-07, sección 5 del diseño): búsqueda por código o titular, filtros por titular, origen,
 * estado calculado y antigüedad mínima del disponible (regla 16: más de 30, 60 o 90 días).
 */
class IndexClientCreditRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'client_id' => ['nullable', 'integer'],
            'origin' => ['nullable', Rule::enum(ClientCreditOrigin::class)],
            'state' => ['nullable', Rule::enum(ClientCreditState::class)],
            'min_age_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'search.string' => 'La búsqueda debe ser texto.',
            'search.max' => 'La búsqueda no puede superar los 100 caracteres.',
            'client_id.integer' => 'El titular no es válido.',
            'origin' => 'El origen no es válido.',
            'state' => 'El estado no es válido.',
            'min_age_days.integer' => 'La antigüedad debe ser un número entero de días.',
            'min_age_days.min' => 'La antigüedad no puede ser negativa.',
            'min_age_days.max' => 'La antigüedad es demasiado grande.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
            'per_page.min' => 'La cantidad por página debe ser al menos 1.',
            'per_page.max' => 'La cantidad por página no puede superar 100.',
        ];
    }
}
