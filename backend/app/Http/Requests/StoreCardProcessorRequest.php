<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCardProcessorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return CardProcessorRules::rules(creating: true);
    }

    public function messages(): array
    {
        return CardProcessorRules::MESSAGES;
    }
}
