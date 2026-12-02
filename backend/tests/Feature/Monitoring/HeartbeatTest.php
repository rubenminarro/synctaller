<?php

namespace Tests\Feature\Monitoring;

use App\Support\Monitoring\Heartbeat;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Latidos al servicio externo (C3, historial 2.120; reglas 6.38): el scheduler cada minuto y el respaldo diario, que
 * avisa si terminó bien o mal.
 */
class HeartbeatTest extends TestCase
{
    private const URL = 'https://uptime.example.com/api/v1/heartbeat/prueba';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Exceptions::fake();
    }

    /**
     * El servicio externo responde con este status (cada test lo fija antes de mandar).
     */
    private function service(int $status = 200): void
    {
        Http::fake([self::URL.'*' => Http::response('', $status)]);
    }

    private function scheduled(string $needle): Event
    {
        // Carga routes/console.php, donde se programa todo.
        $this->app->make(Kernel::class)->all();

        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $event) => str_contains((string) $event->command, $needle) || $event->description === $needle);
        $this->assertNotNull($event, "No está programado: {$needle}");

        return $event;
    }

    public function test_a_heartbeat_pings_its_url_and_a_failure_adds_fail(): void
    {
        config(['monitoring.heartbeats.backup' => self::URL]);
        $this->service();

        Heartbeat::ping('backup');
        Heartbeat::ping('backup', failed: true);

        Http::assertSentInOrder([
            fn (Request $request) => $request->url() === self::URL,
            fn (Request $request) => $request->url() === self::URL.'/fail',
        ]);
    }

    public function test_without_url_nothing_is_sent(): void
    {
        Heartbeat::ping('backup');
        Heartbeat::ping('scheduler', failed: true);

        Http::assertNothingSent();
    }

    public function test_a_failed_ping_is_reported_and_does_not_stop_the_task(): void
    {
        config(['monitoring.heartbeats.scheduler' => self::URL]);
        $this->service(503);

        Heartbeat::ping('scheduler');

        Exceptions::assertReported(RequestException::class);
    }

    public function test_the_scheduler_beats_every_minute(): void
    {
        config(['monitoring.heartbeats.scheduler' => self::URL]);
        $this->service();
        $event = $this->scheduled('heartbeat:scheduler');

        $this->assertSame('* * * * *', $event->expression);

        $event->run($this->app);

        Http::assertSent(fn (Request $request) => $request->url() === self::URL);
    }

    public function test_the_backup_reports_success_and_failure(): void
    {
        config(['monitoring.heartbeats.backup' => self::URL]);
        $this->service();
        $event = $this->scheduled('tenants:backup');

        $event->exitCode = 0;
        $event->callAfterCallbacks($this->app);
        $event->exitCode = 1;
        $event->callAfterCallbacks($this->app);

        Http::assertSentInOrder([
            fn (Request $request) => $request->url() === self::URL,
            fn (Request $request) => $request->url() === self::URL.'/fail',
        ]);
    }
}
