<?php

namespace App\Support\Antivirus;

use App\Exceptions\AntivirusException;
use Illuminate\Support\Facades\Log;

/**
 * `ANTIVIRUS_DRIVER=none` (C2, historial 2.119): para desarrollo y los entornos sin clamd. Fuera de producción deja
 * pasar el archivo sin analizar, con un aviso en el log. En producción se comporta como un antivirus caído: la subida se
 * rechaza (cierre seguro).
 */
final class DisabledScanner implements VirusScanner
{
    public function __construct(private readonly bool $production) {}

    public function scan(string $path): ?string
    {
        if ($this->production) {
            throw AntivirusException::unavailable('ANTIVIRUS_DRIVER=none no se admite en producción.');
        }

        Log::warning('Archivo sin analizar: el antivirus está desactivado (ANTIVIRUS_DRIVER=none).');

        return null;
    }
}
