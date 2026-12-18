<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethod;
use App\Enums\PaymentSettlementStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filtros de los dos listados de la acreditación (CON-02a): los cobros pendientes y las acreditaciones. `status` y
 * `bank_account_id` solo aplican a las acreditaciones; las fechas son las del cobro en pendientes y las de la
 * acreditación en el resto.
 */
class IndexPaymentSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'method' => ['nullable', Rule::in(array_diff(PaymentMethod::values(), [PaymentMethod::CASH->value]))],
            'status' => ['nullable', Rule::enum(PaymentSettlementStatus::class)],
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
            'method.in' => 'El medio de pago no es válido: solo transferencia, cheque o tarjeta.',
            'status' => 'El estado no es válido.',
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
