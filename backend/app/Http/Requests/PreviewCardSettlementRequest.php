<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Vista previa de una liquidación de tarjeta (CON-02b, P-7): los totales sin guardar.
 */
class PreviewCardSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return CardSettlementRules::rules(preview: true);
    }

    public function messages(): array
    {
        return CardSettlementRules::MESSAGES;
    }
}
