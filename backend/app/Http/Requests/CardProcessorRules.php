<?php

namespace App\Http\Requests;

use App\Support\Ruc;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Reglas y mensajes compartidos por el alta y la edición de una procesadora de tarjeta (CON-02b, regla 8 del diseño
 * de CON-02). En la edición todos los campos son opcionales. El RUC es opcional, pero con su dígito verificador (V10).
 */
final class CardProcessorRules
{
    public static function rules(bool $creating, mixed $ignoreId = null): array
    {
        $required = $creating ? ['required'] : ['sometimes', 'required'];

        return [
            'name' => [...$required, 'string', 'max:100', 'regex:/^[\pL\pN\s.,\-&()\']+$/u', Rule::unique('card_processors', 'name')->ignore($ignoreId)],
            'tax_id' => [
                'sometimes',
                'nullable',
                'string',
                'max:20',
                'regex:/^\d+-\d$/',
                function (string $attribute, mixed $value, Closure $fail) {
                    if (is_string($value) && ! Ruc::isValid($value)) {
                        $fail('El dígito verificador del RUC no es correcto.');
                    }
                },
            ],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public const MESSAGES = [
        'name.required' => 'El nombre de la procesadora es obligatorio.',
        'name.string' => 'El nombre de la procesadora debe ser texto.',
        'name.max' => 'El nombre de la procesadora no puede superar los 100 caracteres.',
        'name.regex' => 'El nombre de la procesadora contiene caracteres no permitidos.',
        'name.unique' => 'Ya existe una procesadora con ese nombre.',
        'tax_id.string' => 'El RUC debe ser texto.',
        'tax_id.max' => 'El RUC no puede superar los 20 caracteres.',
        'tax_id.regex' => 'El RUC debe tener la forma 80012345-6: números, un guion y el dígito verificador.',
        'is_active.boolean' => 'El estado de la procesadora debe ser verdadero o falso.',
        'notes.string' => 'Las notas deben ser texto.',
        'notes.max' => 'Las notas no pueden superar los 1000 caracteres.',
    ];
}
