<?php

namespace App\Http\Requests;

/**
 * Campo opcional `cash_session_id` de los cobros, pagos a proveedores y sus anulaciones (COB-03, regla 10): la caja
 * en la que se registra la operación cuando el usuario tiene varias abiertas. Que esté abierta y autorizada lo
 * comprueba `CashSessionService`.
 */
final class CashSessionField
{
    public const RULES = ['nullable', 'integer', 'exists:cash_sessions,id'];

    public const MESSAGES = [
        'cash_session_id.integer' => 'La caja elegida no es válida.',
        'cash_session_id.exists' => 'La caja elegida no existe.',
    ];
}
