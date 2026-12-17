<?php

namespace App\Http\Requests;

use App\Enums\DeductibleBillingMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * Edición de la aseguradora: plazo de pago, plazo habitual de la autorización (SIN-03), modalidad del deducible por defecto
 * (M10), notas y avisos de cobro (M11). Razón social, RUC, email y teléfono se editan en su cliente.
 */
class UpdateInsurerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'deductible_billing_mode' => ['sometimes', 'nullable', Rule::prohibitedIf(fn () => ! config('insurer.deductible_net_mode')), Rule::enum(DeductibleBillingMode::class)],
            'payment_term_days' => [
                'sometimes',
                'nullable',
                'integer',
                'min:0',
                'max:365',
            ],
            // SIN-03, regla 2: plazo habitual de la autorización; propone la vigencia en el formulario.
            'authorization_validity_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            'notes' => [
                'sometimes',
                'nullable',
                'string',
                'max:1000',
                'regex:/^[\pL\pN\s.,;:()\-#@!?%]*$/u',
            ],
            // M11: avisos de cobro a la aseguradora, por tipo (reglas 6.39).
            'notify_invoice_due_soon' => ['sometimes', 'boolean'],
            'notify_invoice_overdue' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'deductible_billing_mode' => [
                'prohibited' => 'La modalidad neta del deducible no está habilitada en este sistema.',
                Enum::class => 'La modalidad del deducible debe ser net_of_deductible.',
            ],
            'payment_term_days' => [
                'integer' => 'El plazo de pago debe ser un número entero de días.',
                'min' => 'El plazo de pago no puede ser negativo.',
                'max' => 'El plazo de pago no puede superar los 365 días.',
            ],
            'authorization_validity_days' => [
                'integer' => 'El plazo de la autorización debe ser un número entero de días.',
                'min' => 'El plazo de la autorización debe ser de al menos 1 día.',
                'max' => 'El plazo de la autorización no puede superar los 365 días.',
            ],
            'notes' => [
                'string' => 'Las notas deben ser un texto válido.',
                'max' => 'Las notas no deben superar los 1000 caracteres.',
                'regex' => 'Las notas contienen caracteres no permitidos.',
            ],
            'notify_invoice_due_soon.boolean' => 'El aviso de factura por vencer debe ser verdadero o falso.',
            'notify_invoice_overdue.boolean' => 'El aviso de factura vencida debe ser verdadero o falso.',
        ];
    }
}
