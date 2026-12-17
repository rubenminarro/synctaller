<?php

namespace App\Http\Requests;

use App\Models\User;
use Closure;

/**
 * Reglas y mensajes compartidos por el alta y la edición de una etapa del siniestro (SIN-02, reglas 3 y 4).
 */
final class ClaimStageRules
{
    public const MESSAGES = [
        'assigned_to.integer' => 'El responsable no es válido.',
        'waiting_on.enum' => 'Indique a quién se espera con un valor válido.',
        'next_follow_up_date.date_format' => 'El próximo seguimiento debe tener el formato AAAA-MM-DD.',
        'next_follow_up_date.after_or_equal' => 'El próximo seguimiento no puede ser anterior a hoy.',
        'notes.string' => 'Las notas deben ser un texto válido.',
        'notes.max' => 'Las notas no deben superar los 5000 caracteres.',
        'document_ids.array' => 'Los documentos deben enviarse como una lista.',
        'document_ids.max' => 'No se pueden vincular más de 50 documentos.',
        'document_ids.*.integer' => 'Cada documento debe ser un identificador válido.',
        'document_ids.*.distinct' => 'Un documento no puede repetirse.',
    ];

    /**
     * Responsable (regla 4): un usuario activo (no dado de baja) que pueda registrar etapas.
     */
    public static function assignee(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $user = User::find($value);

            if ($user === null || ! $user->can('claim-stages.store')) {
                $fail('El responsable debe ser un usuario activo que pueda registrar etapas del siniestro.');
            }
        };
    }
}
