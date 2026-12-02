<?php

namespace Tests\Feature\Uploads;

use App\Exceptions\AntivirusException;
use App\Support\Antivirus\ClamdScanner;
use App\Support\Antivirus\DisabledScanner;
use App\Support\Antivirus\VirusScanner;
use Tests\TestCase;

/**
 * Antivirus de los PDF subidos (C2, historial 2.119; reglas 6.37). El protocolo INSTREAM se prueba contra un clamd
 * simulado en otro proceso (`tests/Fixtures/fake-clamd.php`): la CI no tiene ClamAV. La prueba con el clamd real y el
 * archivo EICAR está en el historial.
 */
class VirusScannerTest extends TestCase
{
    /** Lo que el clamd simulado detecta como virus. No es la firma EICAR: el antivirus del equipo borraría el archivo. */
    private const MARKER = 'SYNCTALLER-FAKE-VIRUS';

    /** @var resource|null */
    private $process = null;

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        parent::tearDown();
    }

    /**
     * Levanta el clamd simulado y devuelve su socket.
     */
    private function fakeClamd(string $mode): string
    {
        $this->process = proc_open(
            [PHP_BINARY, base_path('tests/Fixtures/fake-clamd.php'), $mode],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($this->process);

        $port = trim((string) fgets($pipes[1]));
        $this->assertMatchesRegularExpression('/^\d+$/', $port, 'El clamd simulado informa su puerto.');

        return "tcp://127.0.0.1:{$port}";
    }

    private function scanner(string $socket, int $timeout = 5): ClamdScanner
    {
        return new ClamdScanner($socket, 2, $timeout);
    }

    /**
     * Archivo de unos 200 KB (varios bloques del protocolo); el marcador, si va, cruza el límite del primer bloque.
     */
    private function file(bool $infected): string
    {
        $content = str_repeat('%PDF-1.4 contenido de prueba ', 7000);

        if ($infected) {
            $content = substr_replace($content, self::MARKER, 65536 - 5, 0);
        }

        $path = tempnam(sys_get_temp_dir(), 'clamd');
        file_put_contents($path, $content);

        return $path;
    }

    private function assertUnavailable(callable $scan, string $reason): void
    {
        try {
            $scan();
            $this->fail('El análisis tenía que fallar.');
        } catch (AntivirusException $e) {
            $this->assertSame(503, $e->getStatus());
            $this->assertSame('ANTIVIRUS_UNAVAILABLE', $e->getErrorCode());
            $this->assertSame('No se pudo analizar el archivo. Intente de nuevo en unos minutos.', $e->getMessage());
            $this->assertStringContainsString($reason, $e->reason);
        }
    }

    public function test_a_clean_file_passes_and_an_infected_one_returns_its_signature(): void
    {
        $scanner = $this->scanner($this->fakeClamd('scan'));

        $this->assertNull($scanner->scan($this->file(infected: false)));
        // Todo el archivo llega a clamd, en bloques, aunque el marcador quede partido entre dos.
        $this->assertSame('Synctaller.Test.Marker', $scanner->scan($this->file(infected: true)));
    }

    public function test_a_clamd_error_or_an_unknown_reply_rejects_the_upload(): void
    {
        $file = $this->file(infected: false);

        $this->assertUnavailable(fn () => $this->scanner($this->fakeClamd('error'))->scan($file), 'clamd respondió: INSTREAM size limit exceeded. ERROR');

        proc_terminate($this->process);
        proc_close($this->process);

        $this->assertUnavailable(fn () => $this->scanner($this->fakeClamd('garbage'))->scan($file), 'clamd respondió: PONG');
    }

    public function test_a_closed_connection_rejects_the_upload(): void
    {
        $this->assertUnavailable(fn () => $this->scanner($this->fakeClamd('close'))->scan($this->file(infected: false)), 'clamd');
    }

    public function test_a_clamd_that_does_not_answer_in_time_rejects_the_upload(): void
    {
        $socket = $this->fakeClamd('silent');
        $start = microtime(true);

        $this->assertUnavailable(fn () => $this->scanner($socket, timeout: 1)->scan($this->file(infected: false)), 'clamd no respondió a tiempo.');
        $this->assertLessThan(10, microtime(true) - $start);
    }

    public function test_without_clamd_the_upload_is_rejected(): void
    {
        // Un puerto que estaba libre y ya no escucha nadie.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        $this->assertUnavailable(fn () => $this->scanner('tcp://'.$name)->scan($this->file(infected: false)), 'Sin conexión con clamd');
    }

    public function test_the_disabled_driver_lets_files_through_only_outside_production(): void
    {
        $this->assertNull((new DisabledScanner(production: false))->scan($this->file(infected: true)));

        $this->assertUnavailable(fn () => (new DisabledScanner(production: true))->scan($this->file(infected: false)), 'ANTIVIRUS_DRIVER=none');
    }

    public function test_the_driver_is_chosen_by_configuration(): void
    {
        config(['antivirus.driver' => 'none']);
        $this->assertInstanceOf(DisabledScanner::class, app(VirusScanner::class));

        // Cualquier otro valor, incluido uno mal escrito, usa clamd: nunca queda sin analizar por error.
        foreach (['clamd', 'nada'] as $driver) {
            config(['antivirus.driver' => $driver]);
            $this->assertInstanceOf(ClamdScanner::class, app(VirusScanner::class));
        }
    }

    public function test_none_is_rejected_in_production(): void
    {
        config(['antivirus.driver' => 'none']);
        $this->app->detectEnvironment(fn () => 'production');

        $this->assertUnavailable(fn () => app(VirusScanner::class)->scan($this->file(infected: false)), 'ANTIVIRUS_DRIVER=none');
    }
}
