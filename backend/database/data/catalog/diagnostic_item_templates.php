<?php

/**
 * Plantillas de ítems de diagnóstico: clave estable => [categoría, título, descripción, severidad, requiere reparación,
 * requiere reemplazo, minutos estimados, recomendación].
 */

return [
    'aceite-motor-vencido' => ['mechanical', 'Aceite de motor vencido', 'Revisar kilometraje del último cambio, nivel y color del aceite.', 'medium', false, true, 30, 'Cambio de aceite y filtro.'],
    'correa-distribucion' => ['mechanical', 'Correa de distribución', 'Revisar grietas, desgaste y juego del tensor.', 'critical', false, true, 240, 'Cambiar el kit de distribución completo.'],
    'bujias-encendido' => ['mechanical', 'Bujías de encendido', 'Revisar desgaste y carbonización de los electrodos.', 'medium', false, true, 40, 'Reemplazar el juego de bujías.'],
    'pastillas-delanteras' => ['mechanical', 'Pastillas delanteras desgastadas', 'Medir el espesor de las pastillas delanteras.', 'high', false, true, 60, 'Reemplazar pastillas delanteras.'],
    'liquido-frenos' => ['mechanical', 'Líquido de frenos', 'Revisar nivel y humedad del líquido de frenos.', 'medium', false, true, 20, 'Reemplazar el líquido de frenos.'],
    'disco-freno-alabeado' => ['mechanical', 'Disco de freno delantero alabeado', 'Medir alabeo y espesor del disco.', 'high', false, true, 60, 'Reemplazar el disco.'],
    'filtro-aire' => ['mechanical', 'Filtro de aire saturado', 'Revisar el estado del filtro de aire del motor.', 'medium', false, true, 10, 'Reemplazar el filtro de aire.'],
    'filtro-habitaculo' => ['mechanical', 'Filtro de habitáculo', 'Revisar suciedad del filtro y olor en el aire acondicionado.', 'low', false, true, 10, 'Reemplazar el filtro.'],
    'nivel-refrigerante' => ['mechanical', 'Nivel de refrigerante', 'Revisar nivel y pérdidas del sistema de refrigeración.', 'high', false, true, 15, 'Completar con refrigerante.'],
    'amortiguador-delantero' => ['mechanical', 'Amortiguador delantero', 'Revisar pérdidas de aceite y rebote.', 'critical', false, true, 120, 'Reemplazar ambos amortiguadores delanteros.'],
    'bujes-parrilla' => ['mechanical', 'Bujes de parrilla', 'Revisar grietas y juego en los bujes.', 'high', false, true, 90, 'Reemplazar el juego de bujes.'],
    'kit-embrague' => ['mechanical', 'Kit de embrague', 'Revisar patinamiento y recorrido del pedal.', 'high', false, true, 360, 'Reemplazar el kit de embrague.'],
    'perdida-aceite-motor' => ['mechanical', 'Pérdida de aceite del motor', 'Ubicar el origen de la pérdida (juntas, retenes, cárter).', 'high', true, false, 90, 'Reemplazar la junta o el retén afectado.'],
    'escape-silenciador' => ['mechanical', 'Escape y silenciador', 'Revisar fijaciones, pérdidas y ruidos del escape.', 'medium', true, false, 60, 'Reparar o reemplazar el tramo dañado.'],
    'liquido-direccion' => ['mechanical', 'Nivel de líquido de dirección', 'Revisar nivel y pérdidas de la dirección hidráulica.', 'low', false, false, 10, 'Completar el nivel y controlar pérdidas.'],
    'bateria' => ['electrical', 'Batería', 'Medir tensión en reposo y hacer prueba de carga.', 'medium', false, true, 30, 'Reemplazar la batería si no retiene carga.'],
    'lamparas-delanteras' => ['electrical', 'Lámparas delanteras', 'Revisar luces bajas, altas y de posición.', 'low', false, true, 15, 'Reemplazar la lámpara.'],
    'circuito-luces-traseras' => ['electrical', 'Circuito de luces traseras', 'Revisar el circuito con el tester.', 'medium', true, false, 45, 'Reparar el cableado o el conector afectado.'],
    'sensor-temperatura' => ['electrical', 'Sensor de temperatura', 'Revisar lectura y conectores del sensor.', 'medium', true, false, 45, 'Limpiar conectores y volver a medir.'],
    'alternador' => ['electrical', 'Alternador', 'Medir la tensión de carga con el motor en marcha.', 'critical', true, false, 180, 'Reparar el alternador.'],
    'motor-arranque' => ['electrical', 'Motor de arranque', 'Revisar consumo y funcionamiento del burro de arranque.', 'high', true, false, 120, 'Reparar o reemplazar el motor de arranque.'],
    'limpiaparabrisas' => ['electrical', 'Sistema de limpiaparabrisas', 'Revisar motor, escobillas y sapito.', 'low', false, false, 15, 'Reemplazar las escobillas si barren mal.'],
    'aire-acondicionado' => ['electrical', 'Aire acondicionado sin enfriar', 'Medir presiones y revisar el compresor.', 'medium', true, false, 60, 'Cargar gas y revisar pérdidas.'],
    'alineacion-tren-delantero' => ['tires', 'Alineación del tren delantero', 'Medir convergencia y caída.', 'medium', true, false, 60, 'Alinear y balancear.'],
    'neumaticos' => ['tires', 'Neumáticos', 'Medir la banda de rodamiento y revisar deformaciones.', 'high', false, true, 60, 'Reemplazar los neumáticos.'],
    'presion-neumaticos' => ['tires', 'Presión de neumáticos', 'Medir la presión de las cuatro ruedas.', 'low', false, false, 10, 'Ajustar a la presión del fabricante.'],
    'rueda-auxilio' => ['tires', 'Rueda de auxilio', 'Revisar presión y estado de la rueda de auxilio.', 'low', false, false, 10, 'Inflar o reemplazar la rueda de auxilio.'],
    'abolladura-carroceria' => ['bodywork', 'Abolladura en carrocería', 'Revisar golpes y daño estructural.', 'medium', true, false, 480, 'Desabollar y pintar.'],
    'pintura-opaca' => ['bodywork', 'Pintura opaca', 'Revisar oxidación del barniz.', 'low', true, false, 180, 'Pulido y encerado.'],
    'rayones-paragolpes' => ['bodywork', 'Rayones en paragolpes', 'Revisar profundidad de los rayones.', 'low', true, false, 120, 'Pulir o repintar el paragolpes.'],
    'inspeccion-seguridad' => ['general', 'Inspección general de seguridad', 'Frenos, luces, neumáticos, cinturones y fluidos.', 'low', false, false, 30, 'Informar al cliente lo observado.'],
];
