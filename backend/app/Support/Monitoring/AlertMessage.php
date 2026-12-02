<?php

namespace App\Support\Monitoring;

use Monolog\LogRecord;
use Throwable;

/**
 * Texto del correo de alerta (C3, historial 2.120). Lleva lo necesario para ubicar el error y nada del request: ni el
 * cuerpo, ni el query, ni las cabeceras, ni los argumentos de la traza (podrían traer contraseñas o datos de clientes).
 */
final class AlertMessage
{
    private const TRACE_FRAMES = 10;

    public static function subject(LogRecord $record): string
    {
        return sprintf('[SyncTaller %s] %s: %s', app()->environment(), $record->level->getName(), self::short($record->message, 100));
    }

    public static function body(LogRecord $record, ?Throwable $exception, int $occurrences): string
    {
        $lines = [
            'Mensaje: '.$record->message,
            'Nivel: '.$record->level->getName(),
            'Fecha: '.$record->datetime->setTimezone(new \DateTimeZone(config('app.timezone')))->format('Y-m-d H:i:s T'),
            'Entorno: '.app()->environment().' ('.config('app.url').')',
            'Veces desde el aviso anterior: '.$occurrences,
            'Origen: '.self::origin(),
        ];

        $context = array_diff_key($record->context, ['exception' => true]) + $record->extra;

        if ($context !== []) {
            $lines[] = 'Contexto: '.json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        if ($exception !== null) {
            $lines[] = '';
            $lines[] = 'Excepción: '.$exception::class.': '.$exception->getMessage();
            $lines[] = 'En: '.self::path($exception->getFile()).':'.$exception->getLine();
            $lines[] = 'Traza:';

            foreach (array_slice($exception->getTrace(), 0, self::TRACE_FRAMES) as $i => $frame) {
                $where = isset($frame['file']) ? self::path($frame['file']).':'.($frame['line'] ?? '?') : '[interno]';
                $lines[] = sprintf('  #%d %s %s%s%s()', $i, $where, $frame['class'] ?? '', $frame['type'] ?? '', $frame['function']);
            }
        }

        $lines[] = '';
        $lines[] = 'El mismo error manda a lo sumo un correo por hora. El detalle completo está en el log del servidor.';

        return implode("\n", $lines);
    }

    /**
     * El pedido (método y ruta, sin el query) o el comando. Hay pedido si hay una ruta resuelta o si no corre en consola
     * (en los tests, Laravel corre "en consola" también para los pedidos).
     */
    private static function origin(): string
    {
        $request = app()->bound('request') ? request() : null;

        if ($request === null || (app()->runningInConsole() && $request->route() === null)) {
            return 'consola: '.implode(' ', array_slice($_SERVER['argv'] ?? [], 0, 4));
        }

        return $request->method().' '.$request->getHost().'/'.ltrim($request->path(), '/');
    }

    private static function path(string $file): string
    {
        return str_starts_with($file, base_path()) ? ltrim(substr($file, strlen(base_path())), '\\/') : $file;
    }

    private static function short(string $text, int $length): string
    {
        $line = strtok($text, "\n") ?: '';

        return mb_strlen($line) > $length ? mb_substr($line, 0, $length - 1).'…' : $line;
    }
}
