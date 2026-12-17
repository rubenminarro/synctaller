<?php

namespace App\Http\Requests;

use App\Enums\ClaimStage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Requisito de una aseguradora (SIN-03, regla 12). En el alta (POST) el nombre es obligatorio; al editar (PATCH) todo es
 * opcional. La etapa es del catálogo de SIN-02, sin "Otra". El nombre repetido se controla en InsurerRequirementService.
 */
class InsurerRequirementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $presence = $this->isMethod('post') ? 'required' : 'sometimes';
        $text = 'regex:/^[\pL\pN\s.,;:()\-#@!?%\/°º&\'"]*$/u';

        return [
            'name' => [$presence, 'string', 'min:2', 'max:150', $text],
            'description' => ['sometimes', 'nullable', 'string', 'max:500', $text],
            'stage' => ['sometimes', 'nullable', Rule::enum(ClaimStage::class)->except([ClaimStage::OTHER])],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'El nombre del requisito es obligatorio.',
            'name.min' => 'El nombre del requisito es demasiado corto.',
            'name.max' => 'El nombre del requisito no debe superar los 150 caracteres.',
            'name.regex' => 'El nombre contiene caracteres no permitidos.',
            'description.max' => 'La descripción no debe superar los 500 caracteres.',
            'description.regex' => 'La descripción contiene caracteres no permitidos.',
            'stage.enum' => 'La etapa no es válida.',
            'sort_order.integer' => 'El orden debe ser un número entero.',
            'sort_order.min' => 'El orden no puede ser negativo.',
            'sort_order.max' => 'El orden no puede superar 9999.',
            'is_active.boolean' => 'El indicador de activo debe ser verdadero o falso.',
        ];
    }
}
