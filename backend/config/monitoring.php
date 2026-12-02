<?php

/*
 * Monitoreo (C3, historial 2.120; reglas 6.38): alertas de errores por correo, chequeos de `/up` y latidos para el
 * servicio externo (Better Stack).
 */
return [

    'alerts' => [
        // Destinatarios de las alertas, separados por coma. Vacío: no se manda ningún correo.
        'mail_to' => array_values(array_filter(array_map('trim', explode(',', (string) env('ALERT_MAIL_TO', ''))))),

        // Mailer con el que salen (vacío: el de MAIL_MAILER). Sin cola: si la base falla, la cola también.
        'mailer' => env('ALERT_MAILER'),

        // El mismo error manda a lo sumo un correo cada tantos segundos.
        'throttle_seconds' => (int) env('ALERT_THROTTLE_SECONDS', 3600),

        // Tope de correos por hora, entre todos los errores (el cupo de Resend también es el de los avisos a clientes).
        'max_per_hour' => (int) env('ALERT_MAX_PER_HOUR', 20),

        // Estado del conteo: un archivo en `storage`, no la cache (está en la base central, que puede ser lo que falla).
        'state_path' => storage_path('framework/monitoring/alerts.json'),
    ],

    'health' => [
        // `/up` responde 500 si el disco de `storage` supera este porcentaje usado.
        'disk_max_used_percent' => (int) env('HEALTH_DISK_MAX_USED_PERCENT', 90),

        // Conexión que `/up` comprueba (la central: tiene los talleres, la cola y la cache).
        'database_connection' => 'central',
    ],

    // Latidos (URLs del servicio externo). Vacías: no se manda ninguno. Una falla se avisa con la misma URL más `/fail`.
    'heartbeats' => [
        'scheduler' => env('HEARTBEAT_SCHEDULER_URL'),
        'backup' => env('HEARTBEAT_BACKUP_URL'),
    ],

];
