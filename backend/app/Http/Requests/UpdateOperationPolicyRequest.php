<?php

namespace App\Http\Requests;

use App\Enums\ApprovalMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Política de una operación sensible (SEG-04). PATCH: lo que no llega queda como estaba; un umbral en `null` se borra.
 */
class UpdateOperationPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'mode' => ['sometimes', 'required', Rule::enum(ApprovalMode::class)],
            // Guaraníes enteros, como los documentos.
            'min_amount' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999999999999'],
            'min_age_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
        ];
    }

    public function messages(): array
    {
        return [
            'mode.required' => 'Elija si la operación pide aprobación.',
            'mode' => 'El modo de aprobación no es válido.',
            'min_amount.integer' => 'El monto mínimo debe ser un número entero de guaraníes.',
            'min_amount.min' => 'El monto mínimo debe ser mayor que cero.',
            'min_amount.max' => 'El monto mínimo es demasiado grande.',
            'min_age_days.integer' => 'La antigüedad mínima debe ser un número entero de días.',
            'min_age_days.min' => 'La antigüedad mínima debe ser de al menos 1 día.',
            'min_age_days.max' => 'La antigüedad mínima no debe superar los 3650 días.',
        ];
    }
}
