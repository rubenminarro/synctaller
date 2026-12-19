<?php

namespace App\Http\Requests;

use App\Enums\CardSettlementStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Listado de liquidaciones de tarjeta (CON-02b): búsqueda por número, filtros por estado, procesadora, cuenta y fecha
 * de acreditación.
 */
class IndexCardSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(CardSettlementStatus::class)],
            'card_processor_id' => ['nullable', 'integer'],
            'bank_account_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'search.string' => 'La búsqueda debe ser texto.',
            'search.max' => 'La búsqueda no puede superar los 100 caracteres.',
            'status' => 'El estado no es válido.',
            'card_processor_id.integer' => 'La procesadora no es válida.',
            'bank_account_id.integer' => 'La cuenta no es válida.',
            'date_from.date_format' => 'La fecha desde debe tener el formato AAAA-MM-DD.',
            'date_to.date_format' => 'La fecha hasta debe tener el formato AAAA-MM-DD.',
            'date_to.after_or_equal' => 'La fecha hasta no puede ser anterior a la fecha desde.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
            'per_page.min' => 'La cantidad por página debe ser al menos 1.',
            'per_page.max' => 'La cantidad por página no puede superar 100.',
        ];
    }
}
