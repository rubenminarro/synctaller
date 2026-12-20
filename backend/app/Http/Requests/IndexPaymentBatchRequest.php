<?php

namespace App\Http\Requests;

use App\Enums\PaymentBatchStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentSettlementStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Listado de lotes de pago (CON-03, sección 5 del diseño): búsqueda por código o referencia, filtros por pagador, estado,
 * medio, fecha y estado de la acreditación (`pending`: registrado y sin acreditación vigente; la bandeja de
 * acreditaciones lo usa, regla 12).
 */
class IndexPaymentBatchRequest extends FormRequest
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
            'status' => ['nullable', Rule::enum(PaymentBatchStatus::class)],
            'method' => ['nullable', Rule::in([PaymentMethod::TRANSFER->value, PaymentMethod::CHECK->value])],
            'settlement_status' => ['nullable', Rule::in(['pending', ...array_diff(PaymentSettlementStatus::values(), [PaymentSettlementStatus::CANCELLED->value])])],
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
            'client_id.integer' => 'El pagador no es válido.',
            'status' => 'El estado no es válido.',
            'method.in' => 'El medio no es válido.',
            'settlement_status.in' => 'El estado de la acreditación no es válido.',
            'date_from.date_format' => 'La fecha desde debe tener el formato AAAA-MM-DD.',
            'date_to.date_format' => 'La fecha hasta debe tener el formato AAAA-MM-DD.',
            'date_to.after_or_equal' => 'La fecha hasta no puede ser anterior a la fecha desde.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
            'per_page.min' => 'La cantidad por página debe ser al menos 1.',
            'per_page.max' => 'La cantidad por página no puede superar 100.',
        ];
    }
}
