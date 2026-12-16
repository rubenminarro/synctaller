<?php

namespace App\Http\Requests;

/**
 * Mensajes de validación compartidos por el alta y la edición de una caja (COB-01).
 */
final class CashRegisterMessages
{
    public const MESSAGES = [
        'name.required' => 'El nombre de la caja es obligatorio.',
        'name.string' => 'El nombre de la caja debe ser texto.',
        'name.max' => 'El nombre de la caja no puede superar los 80 caracteres.',
        'name.unique' => 'Ya existe una caja con ese nombre.',
        'is_active.boolean' => 'El estado de la caja debe ser verdadero o falso.',
        'user_ids.array' => 'Los usuarios autorizados deben ser una lista.',
        'user_ids.*.integer' => 'Cada usuario autorizado debe ser un identificador válido.',
        'user_ids.*.distinct' => 'Un usuario no puede repetirse en la lista de autorizados.',
        'user_ids.*.exists' => 'Uno de los usuarios autorizados no existe.',
    ];
}
