<?php

namespace App\Support\Antivirus;

use App\Exceptions\AntivirusException;

/**
 * Análisis antivirus de un archivo subido (C2, historial 2.119; reglas 6.37).
 */
interface VirusScanner
{
    /**
     * El nombre de la firma detectada, o null si el archivo está limpio.
     *
     * @throws AntivirusException si no se pudo analizar
     */
    public function scan(string $path): ?string;
}
