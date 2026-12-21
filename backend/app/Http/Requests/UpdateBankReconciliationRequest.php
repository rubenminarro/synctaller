<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Cambiar el período, la referencia o las notas de una conciliación abierta (CON-04). La cuenta no cambia. Que el
 * período no deje afuera un movimiento marcado lo comprueba el servicio, con la conciliación bloqueada.
 */
class UpdateBankReconciliationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'period_start' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'period_end' => ['sometimes', 'required', 'date_format:Y-m-d'],
            ...StoreBankReconciliationRequest::textRules(),
        ];
    }

    public function messages(): array
    {
        return StoreBankReconciliationRequest::periodMessages();
    }
}
