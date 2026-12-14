<?php

namespace App\Http\Requests;

use App\Enums\CancellationReasonCode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CancelReceptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            // SEG-03: motivo tipificado, opcional.
            'reason_code' => ['nullable', Rule::enum(CancellationReasonCode::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'reason' => [
                'required' => 'El motivo de la cancelación es obligatorio.',
                'string' => 'El motivo debe ser un texto válido.',
                'min' => 'El motivo debe tener al menos 3 caracteres.',
                'max' => 'El motivo no debe superar los 1000 caracteres.',
            ],
            'reason_code' => 'El tipo de motivo no es válido.',
        ];
    }

    /**
     * Motivo tipificado (SEG-03), o `null` si no se eligió.
     */
    public function reasonCode(): ?CancellationReasonCode
    {
        return $this->enum('reason_code', CancellationReasonCode::class);
    }
}
