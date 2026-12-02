<?php

namespace App\Support\Antivirus;

use App\Exceptions\AntivirusException;

/**
 * Análisis con `clamd` (ClamAV) por su socket, con el comando INSTREAM (C2, historial 2.119): el archivo viaja por el
 * socket en bloques (4 bytes de largo, big-endian, y los datos; un bloque de largo 0 termina) y clamd responde
 * `stream: OK`, `stream: <firma> FOUND` o `<motivo> ERROR`, terminado en NUL. Como el archivo viaja por el socket, clamd
 * no necesita permisos sobre los temporales de PHP.
 *
 * Cualquier cosa distinta de una respuesta OK o FOUND (sin conexión, tiempo agotado, error de clamd, respuesta
 * desconocida) lanza AntivirusException: la subida se rechaza.
 */
final class ClamdScanner implements VirusScanner
{
    private const CHUNK = 65536;

    public function __construct(
        private readonly string $socket,
        private readonly int $connectTimeout,
        private readonly int $timeout,
    ) {}

    public function scan(string $path): ?string
    {
        $file = @fopen($path, 'rb');

        if ($file === false) {
            throw AntivirusException::unavailable('No se pudo leer el archivo a analizar.');
        }

        try {
            $stream = $this->connect();
        } catch (AntivirusException $e) {
            fclose($file);

            throw $e;
        }

        try {
            $this->write($stream, "zINSTREAM\0");

            while (! feof($file)) {
                $chunk = fread($file, self::CHUNK);

                if ($chunk === false) {
                    throw AntivirusException::unavailable('No se pudo leer el archivo a analizar.');
                }

                if ($chunk !== '') {
                    $this->write($stream, pack('N', strlen($chunk)).$chunk);
                }
            }

            $this->write($stream, pack('N', 0));

            return $this->parse($this->read($stream));
        } finally {
            fclose($file);
            fclose($stream);
        }
    }

    /**
     * Comprueba que clamd responda (comando PING; lo usa `/up`, C3, historial 2.120).
     *
     * @throws AntivirusException si no responde PONG
     */
    public function ping(): void
    {
        $stream = $this->connect();

        try {
            $this->write($stream, "zPING\0");
            $reply = $this->read($stream);
        } finally {
            fclose($stream);
        }

        if ($reply !== 'PONG') {
            throw AntivirusException::unavailable($reply === '' ? 'clamd no respondió.' : "clamd respondió: {$reply}");
        }
    }

    /**
     * @return resource
     */
    private function connect()
    {
        $stream = @stream_socket_client($this->socket, $errno, $error, $this->connectTimeout);

        if ($stream === false) {
            throw AntivirusException::unavailable("Sin conexión con clamd ({$this->socket}): {$error}");
        }

        stream_set_timeout($stream, $this->timeout);

        return $stream;
    }

    /**
     * @param  resource  $stream
     */
    private function write($stream, string $data): void
    {
        while ($data !== '') {
            $written = @fwrite($stream, $data);

            if ($written === false || $written === 0) {
                throw AntivirusException::unavailable($this->timedOut($stream)
                    ? 'clamd no recibió el archivo a tiempo.'
                    : 'clamd cortó la conexión al recibir el archivo.');
            }

            $data = substr($data, $written);
        }
    }

    /**
     * La respuesta de clamd, hasta el NUL o el cierre de la conexión.
     *
     * @param  resource  $stream
     */
    private function read($stream): string
    {
        $reply = '';

        while (! str_contains($reply, "\0") && ! feof($stream)) {
            $data = fread($stream, 1024);

            if ($this->timedOut($stream)) {
                throw AntivirusException::unavailable('clamd no respondió a tiempo.');
            }

            if ($data === false) {
                break;
            }

            $reply .= $data;
        }

        return trim(strstr($reply, "\0", true) ?: $reply);
    }

    private function parse(string $reply): ?string
    {
        if ($reply === 'stream: OK') {
            return null;
        }

        if (preg_match('/^stream: (.+) FOUND$/', $reply, $match) === 1) {
            return $match[1];
        }

        throw AntivirusException::unavailable($reply === '' ? 'clamd no respondió.' : "clamd respondió: {$reply}");
    }

    /**
     * @param  resource  $stream
     */
    private function timedOut($stream): bool
    {
        return (bool) (stream_get_meta_data($stream)['timed_out'] ?? false);
    }
}
