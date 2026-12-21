<?php

namespace App\Http\Requests;

use App\Enums\ReconciliationMovementType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Marcar movimientos del sistema en una conciliación (CON-04, reglas 4 a 6): tipo e id de cada uno, con la fecha en el
 * extracto si difiere (informativa). Que se puedan conciliar lo comprueba el servicio, con cada movimiento bloqueado.
 */
class StoreBankReconciliationItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'movements' => ['required', 'array', 'min:1', 'max:100'],
            'movements.*.type' => ['required', Rule::enum(ReconciliationMovementType::class)],
            'movements.*.id' => ['required', 'integer', 'min:1'],
            'movements.*.statement_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return [
            'movements.required' => 'Elija al menos un movimiento.',
            'movements.array' => 'Los movimientos no son válidos.',
            'movements.min' => 'Elija al menos un movimiento.',
            'movements.max' => 'Se pueden marcar hasta 100 movimientos a la vez.',
            'movements.*.type.required' => 'El tipo de movimiento es obligatorio.',
            'movements.*.type' => 'El tipo de movimiento no es válido.',
            'movements.*.id.required' => 'El movimiento es obligatorio.',
            'movements.*.id.integer' => 'El movimiento no es válido.',
            'movements.*.id.min' => 'El movimiento no es válido.',
            'movements.*.statement_date.date_format' => 'La fecha en el extracto debe tener el formato AAAA-MM-DD.',
        ];
    }
}
