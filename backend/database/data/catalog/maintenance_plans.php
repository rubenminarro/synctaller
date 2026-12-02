<?php

/**
 * Planes de mantenimiento: clave estable => [nombre, clave del servicio, intervalo en km, intervalo en días, descripción].
 */

return [
    'cambio-aceite' => ['Cambio de aceite', 'cambio-aceite-filtro', 5000, 180, 'Aceite de motor y filtro de aceite.'],
    'rotacion-neumaticos' => ['Rotacion de neumaticos', 'rotacion-neumaticos', 10000, null, 'Rotación para un desgaste parejo.'],
    'alineacion-balanceo' => ['Alineacion y balanceo', 'alineacion-balanceo', 10000, 365, 'Alineación de tren delantero y balanceo de ruedas.'],
];
