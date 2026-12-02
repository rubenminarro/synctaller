<?php

namespace App\Support\Monitoring;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Latidos al servicio externo (Better Stack; C3, historial 2.120): el scheduler avisa que sigue corriendo y el respaldo
 * diario, que terminó bien o mal. Una falla se avisa con la URL del latido más `/fail`. Sin URL configurada no se manda
 * nada. Si el pedido falla, se informa (llega como alerta) y la tarea sigue.
 */
final class Heartbeat
{
    public static function ping(string $name, bool $failed = false): void
    {
        $url = config("monitoring.heartbeats.{$name}");

        if (! is_string($url) || $url === '') {
            return;
        }

        try {
            Http::timeout(10)->connectTimeout(5)->get(rtrim($url, '/').($failed ? '/fail' : ''))->throw();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
