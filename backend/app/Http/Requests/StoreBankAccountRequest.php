<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreBankAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return BankAccountRules::rules(creating: true);
    }

    public function messages(): array
    {
        return BankAccountRules::MESSAGES;
    }
}
