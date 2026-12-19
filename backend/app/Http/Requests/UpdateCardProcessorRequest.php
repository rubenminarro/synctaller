<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCardProcessorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return CardProcessorRules::rules(creating: false, ignoreId: $this->route('cardProcessor'));
    }

    public function messages(): array
    {
        return CardProcessorRules::MESSAGES;
    }
}
