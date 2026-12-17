<?php

namespace App\Http\Requests;

use App\Models\User;
use Closure;

/**
 * Reglas y mensajes compartidos por el alta y la edición de una gestión de cobranza (COB-06).
 */
final class CollectionActionRules
{
    public const MESSAGES = [
        'contact_name.string' => 'La persona contactada debe ser un texto válido.',
        'contact_name.max' => 'La persona contactada no debe superar los 120 caracteres.',
        'notes.string' => 'Las notas deben ser un texto válido.',
        'notes.max' => 'Las notas no deben superar los 5000 caracteres.',
        'next_contact_date.date_format' => 'El próximo contacto debe tener el formato AAAA-MM-DD.',
        'next_contact_date.after_or_equal' => 'El próximo contacto no puede ser anterior a hoy.',
        'assigned_to.integer' => 'El responsable no es válido.',
    ];

    /**
     * Responsable del seguimiento (regla 12): un usuario activo (no dado de baja) que pueda registrar gestiones.
     */
    public static function assignee(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $user = User::find($value);

            if ($user === null || ! $user->can('collection-actions.store')) {
                $fail('El responsable debe ser un usuario activo que pueda registrar gestiones de cobranza.');
            }
        };
    }
}
