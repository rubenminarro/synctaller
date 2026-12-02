<?php

/*
 * clamd simulado para VirusScannerTest y HealthCheckTest (C2 y C3, historial 2.119 y 2.120): atiende los comandos
 * INSTREAM y PING por TCP, en un puerto libre de 127.0.0.1 que escribe en la salida estándar, hasta que el test lo
 * termina. No usa la aplicación.
 *
 * Uso: php fake-clamd.php <modo>
 *   scan     responde FOUND si el archivo contiene MARKER y OK si no (como clamd con una firma), y PONG al PING
 *   error    responde un error de clamd
 *   garbage  responde algo que no es OK, FOUND ni ERROR
 *   silent   no responde
 *   close    cierra la conexión al recibir el comando
 */

const MARKER = 'SYNCTALLER-FAKE-VIRUS';

$mode = $argv[1] ?? 'scan';
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

if ($server === false) {
    fwrite(STDERR, "No se pudo abrir el puerto: {$error}\n");
    exit(1);
}

$name = (string) stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, strrpos($name, ':') + 1)."\n");
fflush(STDOUT);

/**
 * @param  resource  $connection
 */
function readExactly($connection, int $length): ?string
{
    $data = '';

    while (strlen($data) < $length) {
        $chunk = fread($connection, $length - strlen($data));

        if ($chunk === false || ($chunk === '' && feof($connection))) {
            return null;
        }

        $data .= $chunk;
    }

    return $data;
}

while ($connection = @stream_socket_accept($server, -1)) {
    // El comando termina en NUL (zINSTREAM\0, zPING\0).
    $command = '';

    while (! str_ends_with($command, "\0") && ($byte = readExactly($connection, 1)) !== null) {
        $command .= $byte;
    }

    if ($mode === 'close') {
        fclose($connection);

        continue;
    }

    if ($command === "zPING\0" && $mode === 'scan') {
        fwrite($connection, "PONG\0");
        fclose($connection);

        continue;
    }

    if ($command !== "zINSTREAM\0") {
        fwrite($connection, "UNKNOWN COMMAND\0");
        fclose($connection);

        continue;
    }

    $content = '';

    while (($header = readExactly($connection, 4)) !== null) {
        $length = unpack('N', $header)[1];

        if ($length === 0) {
            break;
        }

        $content .= (string) readExactly($connection, $length);
    }

    $reply = match ($mode) {
        'scan' => str_contains($content, MARKER) ? 'stream: Synctaller.Test.Marker FOUND' : 'stream: OK',
        'error' => 'INSTREAM size limit exceeded. ERROR',
        'garbage' => 'PONG',
        default => null,
    };

    if ($reply === null) {
        sleep(30);
    } else {
        fwrite($connection, $reply."\0");
    }

    fclose($connection);
}
