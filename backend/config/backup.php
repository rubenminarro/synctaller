<?php

/*
 * Respaldo diario (`tenants:backup`; V9a y V9b, historial 2.109 y 2.111, y despliegue en 2.113). Se sube al disco
 * `disk` (en producción, `s3`: Cloudflare R2, bucket `synctaller-backups`). La retención de 30 días la aplica la regla
 * de ciclo de vida del bucket: el comando no borra respaldos.
 */
return [

    'disk' => env('BACKUP_DISK', 's3'),

    // Binario de mysqldump (la ruta completa si no está en el PATH del usuario que corre el scheduler).
    'mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),

    // Tiempo máximo de cada mysqldump, en segundos.
    'timeout' => (int) env('BACKUP_TIMEOUT', 3600),

];
