<?php

/**
 * Ítems del checklist de recepción: clave estable => [nombre, tipo, obligatorio, claves de las categorías de servicio].
 * Cada vínculo con una categoría tiene su propia clave (`checklist_link:<ítem>/<categoría>`): uno que el taller quita
 * no vuelve.
 */

return [
    // Identificación y legal.
    'documento-vehiculo' => ['Cédula verde / documento del vehículo', 'boolean', true, ['general']],
    'seguro-vigente' => ['Seguro vigente', 'boolean', true, ['general']],
    // Estado general exterior.
    'danos-carroceria' => ['Rayones o daños visibles en carrocería', 'boolean', true, ['bodywork']],
    'estado-pintura' => ['Estado general de pintura', 'text', false, ['bodywork']],
    // Mecánica básica.
    'nivel-combustible' => ['Nivel de combustible', 'number', true, ['general']],
    'motor-enciende' => ['Motor enciende correctamente', 'boolean', true, ['mechanical']],
    'ruidos-motor' => ['Ruidos extraños en motor', 'boolean', false, ['mechanical']],
    // Neumáticos.
    'estado-neumaticos' => ['Estado de neumáticos', 'text', true, ['tires']],
    'rueda-auxilio' => ['Rueda de auxilio disponible', 'boolean', false, ['tires']],
    // Sistema eléctrico.
    'luces-principales' => ['Luces principales funcionan', 'boolean', true, []],
    'estado-bateria' => ['Estado de batería', 'boolean', false, ['mechanical']],
    // Interior.
    'estado-interior' => ['Estado interior general', 'text', false, ['general']],
    'aire-acondicionado' => ['Aire acondicionado funciona', 'boolean', false, ['mechanical']],
    // Seguridad.
    'frenos' => ['Frenos responden correctamente', 'boolean', true, ['mechanical']],
    // Observaciones.
    'observaciones' => ['Observaciones generales', 'text', false, ['general']],
];
