<?php

namespace App\Http\Requests;

use App\Enums\BankReconciliationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Historial de conciliaciones (CON-04): filtros por cuenta, estado y fechas (conciliaciones cuyo período toca el rango).
 */
class IndexBankReconciliationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'bank_account_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(BankReconciliationStatus::class)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'bank_account_id.integer' => 'La cuenta no es válida.',
            'status' => 'El estado no es válido.',
            'date_from.date_format' => 'La fecha desde debe tener el formato AAAA-MM-DD.',
            'date_to.date_format' => 'La fecha hasta debe tener el formato AAAA-MM-DD.',
            'date_to.after_or_equal' => 'La fecha hasta no puede ser anterior a la fecha desde.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
            'per_page.min' => 'La cantidad por página debe ser al menos 1.',
            'per_page.max' => 'La cantidad por página no puede superar 100.',
        ];
    }
}
