<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Edición de una gestión de cobranza (COB-06, regla 15, P-7): solo las notas, la persona contactada, el próximo
 * contacto, el responsable y marcar el seguimiento como hecho. Lo que pasó en el contacto no cambia: si fue un error,
 * se registra otra gestión.
 */
class UpdateCollectionActionRequest extends FormRequest
{
    private const FIXED = ['client_id', 'invoice_id', 'contacted_at', 'channel', 'result', 'promised_amount', 'promised_date'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            ...array_fill_keys(self::FIXED, ['prohibited']),
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'next_contact_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', CollectionActionRules::assignee()],
            'follow_up_done' => ['sometimes', 'accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            ...CollectionActionRules::MESSAGES,
            ...array_fill_keys(
                array_map(fn (string $field) => "{$field}.prohibited", self::FIXED),
                'Lo registrado en el contacto no se modifica: si fue un error, registre otra gestión.'
            ),
            'follow_up_done.accepted' => 'Para marcar el seguimiento como hecho, envíe true.',
        ];
    }
}
