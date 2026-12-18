<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateBankAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return BankAccountRules::rules(creating: false, ignoreId: $this->route('bankAccount'));
    }

    public function messages(): array
    {
        return BankAccountRules::MESSAGES;
    }
}
