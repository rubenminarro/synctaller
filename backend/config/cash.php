<?php

return [

    // D-07a (COB-03, historial 2.171): ¿exigir una sesión de caja abierta para cobrar o pagar en efectivo? Apagado, el
    // efectivo va a la sesión abierta si la hay y, si no, queda fuera de toda caja. Lo cambia cada taller en su
    // configuración (`cash_session_required`).
    'session_required' => false,

];
