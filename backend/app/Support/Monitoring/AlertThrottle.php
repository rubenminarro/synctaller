<?php

namespace App\Support\Monitoring;

/**
 * Cuántos correos de alerta se mandan (C3, historial 2.120; reglas 6.38): el mismo error, a lo sumo uno cada
 * `throttleSeconds`, y entre todos, `maxPerHour` por hora. Los que se callan se cuentan y salen en el próximo correo de
 * ese error.
 *
 * El estado va en un archivo JSON de `storage`, con un bloqueo exclusivo, y no en la cache: la cache está en la base
 * central, que puede ser justamente lo que falla.
 */
final class AlertThrottle
{
    public function __construct(
        private readonly string $path,
        private readonly int $throttleSeconds,
        private readonly int $maxPerHour,
    ) {}

    /**
     * Anota una ocurrencia del error. Devuelve cuántas veces ocurrió desde el correo anterior (esta incluida) si hay que
     * mandar el correo, o null si se calla.
     */
    public function hit(string $fingerprint, int $now): ?int
    {
        $directory = dirname($this->path);

        if (! is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }

        $handle = @fopen($this->path, 'c+');

        // Sin archivo no hay forma de contar: se manda. Mejor una alerta de más que ninguna.
        if ($handle === false) {
            return 1;
        }

        try {
            flock($handle, LOCK_EX);

            $state = json_decode((string) stream_get_contents($handle), true);
            $state = is_array($state) ? $state : [];
            $sent = array_values(array_filter($state['sent'] ?? [], fn ($time) => is_int($time) && $time > $now - 3600));
            // Los errores que dejaron de ocurrir se olvidan a las 24 horas (`seen`: la última vez que ocurrió).
            $errors = array_filter($state['errors'] ?? [], fn ($error) => is_array($error) && ($error['seen'] ?? 0) > $now - max($this->throttleSeconds, 86400));

            $error = $errors[$fingerprint] ?? ['last' => 0, 'count' => 0];
            $occurrences = $error['count'] + 1;

            if ($now - $error['last'] < $this->throttleSeconds || count($sent) >= $this->maxPerHour) {
                $errors[$fingerprint] = ['last' => $error['last'], 'count' => $occurrences, 'seen' => $now];
                $result = null;
            } else {
                $errors[$fingerprint] = ['last' => $now, 'count' => 0, 'seen' => $now];
                $sent[] = $now;
                $result = $occurrences;
            }

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode(['sent' => $sent, 'errors' => $errors]));
            fflush($handle);

            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
