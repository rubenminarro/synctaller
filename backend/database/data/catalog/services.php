<?php

/**
 * Servicios del catálogo inicial: clave estable => [categoría, nombre, precio de referencia en guaraníes, horas
 * estimadas]. El precio es una referencia que cada taller edita; la resincronización no lo toca.
 */

return [
    'diagnostico-general' => ['general', 'Diagnóstico general', '150000', '1'],
    'escaneo-computarizado' => ['general', 'Escaneo computarizado', '180000', '1'],
    'cambio-aceite-filtro' => ['mechanical', 'Cambio de aceite y filtro', '80000', '0.5'],
    'alineacion-balanceo' => ['mechanical', 'Alineación y balanceo', '120000', '1'],
    'instalacion-amortiguadores' => ['mechanical', 'Instalación de amortiguadores', '200000', '2'],
    'cambio-pastillas-freno' => ['mechanical', 'Cambio de pastillas de freno', '150000', '1.5'],
    'cambio-correa-distribucion' => ['mechanical', 'Cambio de correa de distribución', '650000', '4'],
    'afinamiento-motor' => ['mechanical', 'Afinamiento de motor', '300000', '2.5'],
    'cambio-embrague' => ['mechanical', 'Cambio de embrague', '900000', '6'],
    'desabollado-puerta' => ['bodywork', 'Desabollado y preparación de puerta', '450000', '6'],
    'pintura-puerta-trasera' => ['bodywork', 'Pintura general de puerta trasera', '500000', '8'],
    'pulido-encerado' => ['bodywork', 'Pulido y encerado', '250000', '3'],
    'diagnostico-electrico' => ['electrical', 'Diagnóstico eléctrico', '100000', '1.5'],
    'cambio-bateria' => ['electrical', 'Cambio de batería', '50000', '0.5'],
    'reparacion-alternador' => ['electrical', 'Reparación de alternador', '350000', '3'],
    'rotacion-neumaticos' => ['tires', 'Rotación de neumáticos', '60000', '0.5'],
    'montaje-balanceo-neumaticos' => ['tires', 'Montaje y balanceo de neumáticos', '100000', '1'],
];
