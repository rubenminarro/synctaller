<?php

namespace Tests\Feature\Monitoring;

use App\Exceptions\BudgetException;
use App\Exceptions\TenantException;
use App\Support\Monitoring\AlertThrottle;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

/**
 * Alertas de errores por correo (C3, historial 2.120; reglas 6.38): canal de log `alerts` y su agrupación.
 */
class AlertMailTest extends TestCase
{
    private string $statePath;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'monitoring.alerts.mail_to' => ['alertas@mail.com.py'],
            'monitoring.alerts.mailer' => 'array',
        ]);
        $this->statePath = sys_get_temp_dir().'/synctaller-alerts-'.uniqid().'.json';
        $this->throttle(maxPerHour: 20);
    }

    protected function tearDown(): void
    {
        @unlink($this->statePath);

        parent::tearDown();
    }

    private function throttle(int $maxPerHour): void
    {
        $this->app->instance(AlertThrottle::class, new AlertThrottle($this->statePath, 3600, $maxPerHour));
        // El canal guarda su handler: se vuelve a armar con el conteo de este test.
        Log::forgetChannel('alerts');
        Log::forgetChannel('stack');
    }

    /**
     * @return list<SentMessage>
     */
    private function alerts(): array
    {
        return array_values(Mail::mailer('array')->getSymfonyTransport()->messages()->all());
    }

    private function body(SentMessage $message): string
    {
        return $message->getOriginalMessage()->getTextBody();
    }

    public function test_an_unhandled_error_sends_an_alert_without_the_request_data(): void
    {
        Route::post('/prueba-falla', fn () => throw new RuntimeException('Falla de prueba.'));

        $this->post('/prueba-falla?token=secreto-del-query', ['password' => 'secreto-del-cuerpo'])->assertStatus(500);

        $this->assertCount(1, $alerts = $this->alerts());
        $email = $alerts[0]->getOriginalMessage();
        $this->assertSame('alertas@mail.com.py', $email->getTo()[0]->getAddress());
        $this->assertSame('[SyncTaller testing] ERROR: Falla de prueba.', $email->getSubject());

        $body = $this->body($alerts[0]);
        $this->assertStringContainsString('Excepción: RuntimeException: Falla de prueba.', $body);
        $this->assertStringContainsString('En: tests'.DIRECTORY_SEPARATOR.'Feature'.DIRECTORY_SEPARATOR.'Monitoring'.DIRECTORY_SEPARATOR.'AlertMailTest.php:', $body);
        $this->assertMatchesRegularExpression('/^Origen: POST [^\s\/]+\/prueba-falla$/m', $body);
        $this->assertStringContainsString('Veces desde el aviso anterior: 1', $body);
        $this->assertStringNotContainsString('secreto', $body);
    }

    public function test_warnings_and_business_errors_do_not_send_alerts(): void
    {
        Log::warning('Algo para revisar.');
        Log::info('Dato.');

        $this->assertSame([], $this->alerts());

        // Las AppException de negocio (4xx) no se informan; las de 5xx sí.
        $handler = $this->app->make(ExceptionHandler::class);
        $this->assertFalse($handler->shouldReport(new BudgetException('No editable.', 422, 'BUDGET_NOT_EDITABLE')));
        $this->assertFalse($handler->shouldReport(TenantException::notFound()));
        $this->assertTrue($handler->shouldReport(TenantException::unavailable()));
    }

    public function test_the_same_error_sends_at_most_one_alert_per_hour_with_the_count(): void
    {
        Log::error('Falló el respaldo del taller.', ['tenant_id' => 3]);
        Log::error('Falló el respaldo del taller.', ['tenant_id' => 3]);
        Log::error('Falló el respaldo del taller.', ['tenant_id' => 3]);

        $this->assertCount(1, $this->alerts());
        $this->assertStringContainsString('Contexto: {"tenant_id":3', $this->body($this->alerts()[0]));

        $this->travel(61)->minutes();
        Log::error('Falló el respaldo del taller.', ['tenant_id' => 3]);

        $this->assertCount(2, $alerts = $this->alerts());
        // Las dos calladas más esta.
        $this->assertStringContainsString('Veces desde el aviso anterior: 3', $this->body($alerts[1]));
    }

    public function test_all_errors_together_respect_the_hourly_cap(): void
    {
        $this->throttle(maxPerHour: 2);

        Log::error('Primer error.');
        Log::error('Segundo error.');
        Log::error('Tercer error.');

        $this->assertCount(2, $this->alerts());

        $this->travel(61)->minutes();
        Log::error('Tercer error.');

        $this->assertCount(3, $alerts = $this->alerts());
        $this->assertStringContainsString('Veces desde el aviso anterior: 2', $this->body($alerts[2]));
    }

    public function test_without_recipients_nothing_is_sent(): void
    {
        config(['monitoring.alerts.mail_to' => []]);

        Log::error('Error sin destinatario.');

        $this->assertSame([], $this->alerts());
    }

    public function test_a_failed_send_does_not_break_the_request_nor_loop(): void
    {
        config(['monitoring.alerts.mailer' => 'inexistente']);
        Log::forgetChannel('alerts');
        Log::forgetChannel('stack');

        // No lanza: el error del envío queda como aviso (warning), que no dispara otro correo.
        Log::error('Error con el correo roto.');

        $this->assertSame([], $this->alerts());
        $this->assertFileExists($this->statePath, 'El error se contó aunque el correo no salió.');
    }
}
