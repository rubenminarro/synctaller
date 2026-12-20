<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Vista previa de un lote de pago (CON-03, regla 6): la imputación por factura sin guardar.
 */
class PreviewPaymentBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return PaymentBatchRules::rules(preview: true);
    }

    public function messages(): array
    {
        return PaymentBatchRules::MESSAGES;
    }
}
