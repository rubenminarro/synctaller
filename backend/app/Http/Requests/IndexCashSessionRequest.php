<?php

namespace App\Http\Requests;

use App\Enums\CashSessionStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Historial de sesiones de caja (COB-02): filtros por caja, estado, usuario (abrió o cerró) y fechas de apertura.
 */
class IndexCashSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cash_register_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(CashSessionStatus::class)],
            'user_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'cash_register_id.integer' => 'La caja debe ser un identificador válido.',
            'status.enum' => 'El estado debe ser open, closing o closed.',
            'user_id.integer' => 'El usuario debe ser un identificador válido.',
            'date_from.date_format' => 'La fecha desde debe tener el formato AAAA-MM-DD.',
            'date_to.date_format' => 'La fecha hasta debe tener el formato AAAA-MM-DD.',
            'date_to.after_or_equal' => 'La fecha hasta no puede ser anterior a la fecha desde.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
            'per_page.min' => 'La cantidad por página debe ser al menos 1.',
            'per_page.max' => 'La cantidad por página no puede superar 100.',
        ];
    }
}
