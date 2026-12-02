<?php

namespace App\Support\Monitoring;

use App\Exceptions\AntivirusException;
use App\Support\Antivirus\ClamdScanner;
use App\Support\Antivirus\VirusScanner;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Chequeos de `/up` (C3, historial 2.120; reglas 6.38), en el evento DiagnosingHealth de Laravel: si alguno falla,
 * `/up` responde 500 sin decir cuál (el motivo va al log y de ahí a la alerta por correo). El servicio externo consulta
 * `/up` cada pocos minutos.
 *
 * 1. La base central responde.
 * 2. El antivirus responde (con el driver `clamd`; con `none` en producción, falla: las subidas de PDF se rechazan).
 * 3. El disco de `storage` no supera el porcentaje configurado.
 */
final class HealthChecks
{
    public function handle(DiagnosingHealth $event): void
    {
        $this->database();
        $this->antivirus();
        $this->disk();
    }

    private function database(): void
    {
        try {
            DB::connection(config('monitoring.health.database_connection', 'central'))->select('select 1');
        } catch (Throwable $e) {
            throw new RuntimeException('Chequeo de /up: la base central no responde. '.$e->getMessage(), 0, $e);
        }
    }

    private function antivirus(): void
    {
        $scanner = app(VirusScanner::class);

        if (! $scanner instanceof ClamdScanner) {
            if (app()->environment('production')) {
                throw new RuntimeException('Chequeo de /up: ANTIVIRUS_DRIVER=none en producción; las subidas de PDF se rechazan.');
            }

            return;
        }

        try {
            $scanner->ping();
        } catch (AntivirusException $e) {
            throw new RuntimeException('Chequeo de /up: el antivirus no responde. '.$e->reason);
        }
    }

    private function disk(): void
    {
        $total = @disk_total_space(storage_path());
        $free = @disk_free_space(storage_path());

        if (! $total || $free === false) {
            throw new RuntimeException('Chequeo de /up: no se pudo medir el espacio en disco.');
        }

        $used = (int) round(100 * (1 - $free / $total));
        $max = (int) config('monitoring.health.disk_max_used_percent', 90);

        if ($used > $max) {
            throw new RuntimeException("Chequeo de /up: el disco está al {$used} % (máximo {$max} %).");
        }
    }
}
