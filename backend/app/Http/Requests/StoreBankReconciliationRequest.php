<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Abrir una conciliación (CON-04, regla 1): cuenta, período del extracto, referencia y notas. La cuenta puede estar
 * inactiva (regla 11). Una abierta por cuenta y los períodos sin superponerse los comprueba el servicio (regla 10).
 */
class StoreBankReconciliationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'period_start' => ['required', 'date_format:Y-m-d'],
            'period_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_start'],
            ...self::textRules(),
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function textRules(): array
    {
        return [
            'statement_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'bank_account_id.required' => 'La cuenta es obligatoria.',
            'bank_account_id.integer' => 'La cuenta no es válida.',
            'bank_account_id.exists' => 'La cuenta no existe.',
            ...self::periodMessages(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function periodMessages(): array
    {
        return [
            'period_start.required' => 'La fecha desde del extracto es obligatoria.',
            'period_start.date_format' => 'La fecha desde debe tener el formato AAAA-MM-DD.',
            'period_end.required' => 'La fecha hasta del extracto es obligatoria.',
            'period_end.date_format' => 'La fecha hasta debe tener el formato AAAA-MM-DD.',
            'period_end.after_or_equal' => 'La fecha hasta no puede ser anterior a la fecha desde.',
            'statement_reference.string' => 'La referencia del extracto debe ser texto.',
            'statement_reference.max' => 'La referencia del extracto no debe superar los 100 caracteres.',
            'notes.string' => 'Las notas deben ser texto.',
            'notes.max' => 'Las notas no deben superar los 1000 caracteres.',
        ];
    }
}
