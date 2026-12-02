<?php

use App\Support\Monitoring\Heartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Recordatorios a clientes y cuentas por pagar (requiere schedule:run cada minuto y queue:work). La hora es de cada
// taller: el comando la compara en cada uno y le despacha un job cuando llega, una vez por día (T3, paso 5; historial
// 2.97). Sin taller activo ni consultas a la conexión por defecto (fallo cerrado, TD10).
Schedule::command('notifications:send-reminders --due')
    ->everyMinute()
    ->withoutOverlapping();

// Respaldo diario a R2 de la central, la base de cada taller y sus archivos (historial 2.113). A las 03:00 de Paraguay,
// fuera del horario del taller; la retención de 30 días la aplica el bucket.
Schedule::command('tenants:backup')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onSuccess(fn () => Heartbeat::ping('backup'))
    ->onFailure(fn () => Heartbeat::ping('backup', failed: true));

// Latido del scheduler para el servicio externo (C3, historial 2.120): si deja de llegar, el cron o el scheduler no
// corren. Sin HEARTBEAT_SCHEDULER_URL no manda nada.
Schedule::call(fn () => Heartbeat::ping('scheduler'))
    ->name('heartbeat:scheduler')
    ->everyMinute();
