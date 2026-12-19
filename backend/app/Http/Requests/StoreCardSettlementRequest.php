<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Registrar una liquidación de tarjeta (CON-02b, reglas 9 a 11 del diseño de CON-02).
 */
class StoreCardSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return CardSettlementRules::rules(preview: false);
    }

    public function messages(): array
    {
        return CardSettlementRules::MESSAGES;
    }
}
