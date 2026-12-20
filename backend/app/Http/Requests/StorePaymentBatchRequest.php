<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Registrar un lote de pago (CON-03, reglas 1 a 8 del diseño).
 */
class StorePaymentBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return PaymentBatchRules::rules(preview: false);
    }

    public function messages(): array
    {
        return PaymentBatchRules::MESSAGES;
    }
}
