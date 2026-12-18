<?php

namespace App\Http\Requests;

use App\Enums\BankAccountType;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * Reglas y mensajes compartidos por el alta y la edición de una cuenta bancaria (CON-01, reglas 6.48). En la edición
 * todos los campos son opcionales.
 */
final class BankAccountRules
{
    public static function rules(bool $creating, mixed $ignoreId = null): array
    {
        $required = $creating ? ['required'] : ['sometimes', 'required'];

        return [
            'name' => [...$required, 'string', 'max:80', Rule::unique('bank_accounts', 'name')->ignore($ignoreId)],
            'bank_name' => [...$required, 'string', 'max:100', 'regex:/^[\pL\pN\s.,\-&()]+$/u'],
            'account_type' => [...$required, Rule::enum(BankAccountType::class)],
            'account_number' => [...$required, 'string', 'max:50', 'regex:/^[\pL\pN.\-]+$/u'],
            'holder_name' => ['sometimes', 'nullable', 'string', 'max:150', 'regex:/^[\pL\pN\s.,\-&()\']+$/u'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public const MESSAGES = [
        'name.required' => 'El nombre de la cuenta es obligatorio.',
        'name.string' => 'El nombre de la cuenta debe ser texto.',
        'name.max' => 'El nombre de la cuenta no puede superar los 80 caracteres.',
        'name.unique' => 'Ya existe una cuenta con ese nombre.',
        'bank_name.required' => 'El banco es obligatorio.',
        'bank_name.string' => 'El banco debe ser texto.',
        'bank_name.max' => 'El banco no puede superar los 100 caracteres.',
        'bank_name.regex' => 'El banco contiene caracteres no permitidos.',
        'account_type.required' => 'El tipo de cuenta es obligatorio.',
        'account_type.'.Enum::class => 'El tipo de cuenta debe ser checking o savings.',
        'account_number.required' => 'El número de cuenta es obligatorio.',
        'account_number.string' => 'El número de cuenta debe ser texto.',
        'account_number.max' => 'El número de cuenta no puede superar los 50 caracteres.',
        'account_number.regex' => 'El número de cuenta solo admite letras, números, guiones y puntos.',
        'holder_name.string' => 'El titular debe ser texto.',
        'holder_name.max' => 'El titular no puede superar los 150 caracteres.',
        'holder_name.regex' => 'El titular contiene caracteres no permitidos.',
        'is_active.boolean' => 'El estado de la cuenta debe ser verdadero o falso.',
        'notes.string' => 'Las notas deben ser texto.',
        'notes.max' => 'Las notas no pueden superar los 1000 caracteres.',
    ];
}
