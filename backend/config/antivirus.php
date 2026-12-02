<?php

/*
 * Antivirus de los archivos subidos que no se re-codifican: hoy, los PDF de los documentos de siniestros (C2, historial
 * 2.119; reglas 6.37). Se analizan con `clamd` (ClamAV) por su socket, con el comando INSTREAM. Si el antivirus no
 * responde, la subida se rechaza (503 ANTIVIRUS_UNAVAILABLE).
 */
return [

    // `clamd` o `none`. `none` deja pasar los archivos sin analizar, con un aviso en el log, y solo fuera de producción:
    // en producción se trata como antivirus caído. Cualquier otro valor usa `clamd`.
    'driver' => env('ANTIVIRUS_DRIVER', 'clamd'),

    // Socket de clamd: `unix:///run/clamav/clamd.ctl` (Ubuntu) o `tcp://127.0.0.1:3310`.
    'socket' => env('CLAMAV_SOCKET', 'unix:///run/clamav/clamd.ctl'),

    // Segundos para conectar y para recibir la respuesta del análisis.
    'connect_timeout' => (int) env('CLAMAV_CONNECT_TIMEOUT', 2),
    'timeout' => (int) env('CLAMAV_TIMEOUT', 30),

];
