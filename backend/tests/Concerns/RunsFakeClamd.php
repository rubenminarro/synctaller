<?php

namespace Tests\Concerns;

/**
 * Levanta el clamd simulado (`tests/Fixtures/fake-clamd.php`) en otro proceso y lo termina al final del test
 * (C2 y C3, historial 2.119 y 2.120): la CI no tiene ClamAV.
 */
trait RunsFakeClamd
{
    /** @var resource|null */
    private $fakeClamdProcess = null;

    /**
     * Levanta el clamd simulado en el modo indicado y devuelve su socket (`tcp://127.0.0.1:<puerto>`).
     */
    protected function fakeClamd(string $mode): string
    {
        $this->stopFakeClamd();

        $this->fakeClamdProcess = proc_open(
            [PHP_BINARY, base_path('tests/Fixtures/fake-clamd.php'), $mode],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($this->fakeClamdProcess);

        $port = trim((string) fgets($pipes[1]));
        $this->assertMatchesRegularExpression('/^\d+$/', $port, 'El clamd simulado informa su puerto.');

        return "tcp://127.0.0.1:{$port}";
    }

    /**
     * Un socket donde no escucha nadie: un puerto que estaba libre y se cerró.
     */
    protected function closedClamdSocket(): string
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        return 'tcp://'.$name;
    }

    protected function stopFakeClamd(): void
    {
        if (is_resource($this->fakeClamdProcess)) {
            proc_terminate($this->fakeClamdProcess);
            proc_close($this->fakeClamdProcess);
        }

        $this->fakeClamdProcess = null;
    }

    protected function tearDown(): void
    {
        $this->stopFakeClamd();

        parent::tearDown();
    }
}
