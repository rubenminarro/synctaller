<?php

namespace App\Http\Requests;

use App\Enums\ClaimRequirementStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Marca de un requisito de la aseguradora en el siniestro (SIN-03, regla 14): cumplido, no corresponde o pendiente, con
 * notas y un documento del siniestro opcionales. El documento se valida en InsurerRequirementService.
 */
class MarkClaimRequirementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(ClaimRequirementStatus::class)],
            'notes' => ['nullable', 'string', 'max:500', 'regex:/^[\pL\pN\s.,;:()\-#@!?%\/°º&\'"]*$/u'],
            'claim_document_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'status.required' => 'Indique si el requisito está cumplido, no corresponde o sigue pendiente.',
            'status.enum' => 'La marca debe ser done, not_applicable o pending.',
            'notes.max' => 'Las notas no deben superar los 500 caracteres.',
            'notes.regex' => 'Las notas contienen caracteres no permitidos.',
            'claim_document_id.integer' => 'El documento no es válido.',
        ];
    }
}
