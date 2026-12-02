<?php

namespace Tests\Feature\Monitoring;

use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Concerns\RunsFakeClamd;
use Tests\TestCase;

/**
 * Chequeos de `/up` (C3, historial 2.120; reglas 6.38): base central, antivirus y disco. Si alguno falla, `/up` responde
 * 500 sin decir cuál, y el motivo se informa (va al log y a la alerta por correo).
 */
class HealthCheckTest extends TestCase
{
    use RunsFakeClamd;

    protected function setUp(): void
    {
        parent::setUp();

        // Con debug, Laravel relanza la excepción del chequeo en lugar de responder 500.
        config(['app.debug' => false, 'monitoring.health.disk_max_used_percent' => 100]);
        Exceptions::fake();
    }

    private function assertDown(string $reason): void
    {
        $this->getJson('/up')->assertStatus(500)->assertExactJson(['status' => 'down']);

        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), $reason));
    }

    public function test_up_when_everything_answers(): void
    {
        $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);

        config(['antivirus.driver' => 'clamd', 'antivirus.socket' => $this->fakeClamd('scan')]);
        $this->getJson('/up')->assertOk();

        Exceptions::assertNothingReported();
    }

    public function test_down_when_the_central_database_does_not_answer(): void
    {
        config([
            'database.connections.central_rota' => ['driver' => 'sqlite', 'database' => base_path('database/no-existe.sqlite')],
            'monitoring.health.database_connection' => 'central_rota',
        ]);

        $this->assertDown('la base central no responde');
    }

    public function test_down_when_clamd_does_not_answer(): void
    {
        config(['antivirus.driver' => 'clamd', 'antivirus.socket' => $this->closedClamdSocket()]);

        $this->assertDown('el antivirus no responde. Sin conexión con clamd');
    }

    public function test_down_in_production_without_antivirus(): void
    {
        config(['antivirus.driver' => 'none']);
        $this->app->detectEnvironment(fn () => 'production');

        $this->assertDown('ANTIVIRUS_DRIVER=none en producción');
    }

    public function test_down_when_the_disk_is_almost_full(): void
    {
        config(['monitoring.health.disk_max_used_percent' => 0]);

        $this->assertDown('el disco está al');
    }
}
