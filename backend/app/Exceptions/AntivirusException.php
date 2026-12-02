<?php

namespace App\Exceptions;

use App\Models\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * El antivirus no pudo analizar un archivo (C2, historial 2.119; reglas 6.37): la subida se rechaza. El motivo técnico
 * (`reason`) va al log, nunca al mensaje.
 */
class AntivirusException extends AppException
{
    public string $reason = '';

    public static function unavailable(string $reason): self
    {
        $exception = new self('No se pudo analizar el archivo. Intente de nuevo en unos minutos.', 503, 'ANTIVIRUS_UNAVAILABLE');
        $exception->reason = $reason;

        return $exception;
    }

    /**
     * Una sola línea de error con el motivo, en lugar del informe con la traza que Laravel hace de toda AppException:
     * la traza no dice nada y el motivo sí.
     */
    public function report(): void
    {
        Log::error('Antivirus no disponible: la subida se rechaza.', [
            'reason' => $this->reason,
            'tenant_id' => Tenant::current()?->getKey(),
            'user_id' => auth()->id(),
        ]);
    }
}
