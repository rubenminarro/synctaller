<?php

namespace Tests\Feature\Tenancy;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PharData;
use Tests\TestCase;

/**
 * `tenants:backup` (historial 2.113): vuelca la central y la base de cada taller con base, comprime sus dos carpetas de
 * storage y lo sube al disco de respaldos. mysqldump se simula con `Process::fake`, que escribe el volcado donde el
 * comando lo pide; los archivos de storage van en una carpeta temporal, como en PrivatizeTenantFilesCommandTest. Cada
 * test falla si se quita la protección que cubre.
 */
class BackupTenantsCommandTest extends TestCase
{
    private string $root;

    /** @var list<array{command: list<string>, options: string}> */
    private array $dumps = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('framework/testing/backup-tenants');
        (new Filesystem)->deleteDirectory($this->root);

        config([
            'filesystems.disks.public.root' => $this->root.'/public/tenants/{tenant}',
            'filesystems.disks.tenant_private.root' => $this->root.'/tenants/{tenant}/private',
            'database.connections.central.username' => 'synctaller',
            'database.connections.central.password' => 'clave"secreta',
            'database.connections.central.host' => '127.0.0.1',
            'database.connections.central.port' => '3306',
            'database.connections.central.unix_socket' => '',
            'backup.disk' => 'backups',
        ]);
        Storage::fake('backups');

        $this->fakeMysqldump();
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_it_backs_up_the_central_database_and_every_tenant_with_a_database(): void
    {
        $suspended = $this->tenant('suspendido', ['status' => TenantStatus::SUSPENDED]);
        $cancelled = $this->tenant('baja', ['status' => TenantStatus::CANCELLED, 'cancelled_at' => now()]);
        $deleted = $this->tenant('borrado', ['status' => TenantStatus::CANCELLED, 'cancelled_at' => now(), 'database_deleted_at' => now()]);
        $provisioning = $this->tenant('alta', ['status' => TenantStatus::PROVISIONING]);

        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(3, 0, 0));
        $workDirs = $this->workDirs();

        $this->artisan('tenants:backup')
            ->expectsOutput('La base central: respaldada.')
            ->expectsOutput('Taller #'.self::TEST_TENANT_ID.' (Taller de prueba): respaldado (base).')
            ->expectsOutput("Taller #{$suspended->id} (Taller suspendido): respaldado (base).")
            ->expectsOutput("Taller #{$cancelled->id} (Taller baja): respaldado (base).")
            ->expectsOutput('Respaldo 2026-12-01-030000 terminado.')
            ->assertExitCode(0);

        $prefix = '2026-12-01-030000';
        $this->assertSame('-- volcado de '.config('database.connections.central.database'), $this->gunzip("{$prefix}/central.sql.gz"));

        foreach ([Tenant::find(self::TEST_TENANT_ID), $suspended, $cancelled] as $tenant) {
            $this->assertSame("-- volcado de {$tenant->database}", $this->gunzip("{$prefix}/tenant-{$tenant->id}/database.sql.gz"));
        }

        // Sin base (borrada a los 5 años) o sin alta terminada, no se respalda.
        foreach ([$deleted, $provisioning] as $tenant) {
            $this->assertSame([], Storage::disk('backups')->allFiles("{$prefix}/tenant-{$tenant->id}"));
        }
        $this->assertCount(4, $this->dumps);

        // No deja la carpeta de trabajo (volcados ni el archivo con la contraseña).
        $this->assertSame($workDirs, $this->workDirs());
    }

    public function test_the_password_goes_in_an_options_file_and_not_in_the_command_line(): void
    {
        $this->artisan('tenants:backup', ['--tenant' => [self::TEST_TENANT_ID]])->assertExitCode(0);

        [$dump] = $this->dumps;
        $command = implode(' ', $dump['command']);

        $this->assertStringNotContainsString('secreta', $command);
        $this->assertStringStartsWith('--defaults-extra-file=', $dump['command'][1]);
        $this->assertStringContainsString('password="clave\"secreta"', $dump['options']);
        $this->assertStringContainsString('user="synctaller"', $dump['options']);

        foreach (['--single-transaction', '--routines', '--no-tablespaces', '--default-character-set=utf8mb4'] as $option) {
            $this->assertContains($option, $dump['command']);
        }
        $this->assertSame(Tenant::find(self::TEST_TENANT_ID)->database, end($dump['command']));
    }

    /**
     * Con GTID activo (el valor por defecto de MySQL 9.7), mysqldump agrega `SET @@SESSION.SQL_LOG_BIN` y
     * `SET @@GLOBAL.GTID_PURGED`, que el usuario de la aplicación no puede ejecutar: la restauración fallaba con
     * `ERROR 1227` (historial 2.124).
     */
    public function test_the_dump_leaves_out_the_gtid_statements_so_the_app_user_can_import_it(): void
    {
        $this->artisan('tenants:backup', ['--tenant' => [self::TEST_TENANT_ID]])->assertExitCode(0);

        [$dump] = $this->dumps;

        $this->assertContains('--set-gtid-purged=OFF', $dump['command']);
    }

    public function test_it_archives_the_public_and_private_folders_of_each_tenant(): void
    {
        $id = self::TEST_TENANT_ID;
        $this->writeFile("public/tenants/{$id}/branding/logo.png", 'logo');
        $this->writeFile("tenants/{$id}/private/receptions/1/foto.jpg", 'foto');
        $this->writeFile("tenants/{$id}/private/claims/2/poliza.pdf", 'poliza');

        $this->artisan('tenants:backup', ['--tenant' => [$id]])
            ->expectsOutput("Taller #{$id} (Taller de prueba): respaldado (base, archivos públicos, archivos privados).")
            ->assertExitCode(0);

        [$public] = Storage::disk('backups')->allFiles();
        $prefix = dirname($public, 2);

        $this->assertSame(['branding/logo.png' => 'logo'], $this->untar("{$prefix}/tenant-{$id}/public.tar.gz"));
        $this->assertSame([
            'claims/2/poliza.pdf' => 'poliza',
            'receptions/1/foto.jpg' => 'foto',
        ], $this->untar("{$prefix}/tenant-{$id}/private.tar.gz"));
    }

    public function test_a_failing_tenant_does_not_stop_the_others_and_ends_with_code_1(): void
    {
        Log::spy();
        $broken = $this->tenant('roto');
        $other = $this->tenant('sano');

        $this->fakeMysqldump(failFor: $broken->database);

        $this->artisan('tenants:backup')
            ->expectsOutput("Taller #{$broken->id} (Taller roto): falló el respaldo. El detalle está en el log.")
            ->expectsOutput("Taller #{$other->id} (Taller sano): respaldado (base).")
            ->assertExitCode(1);

        $files = Storage::disk('backups')->allFiles();
        $this->assertEmpty(preg_grep("#/tenant-{$broken->id}/#", $files));
        $this->assertNotEmpty(preg_grep("#/tenant-{$other->id}/database\.sql\.gz$#", $files));

        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'Falló el respaldo del taller.'
            && $context['tenant_id'] === $broken->id
            && str_contains($context['exception'], 'Access denied'))->once();
    }

    public function test_with_tenant_it_skips_the_central_database_and_rejects_tenants_without_a_database(): void
    {
        $deleted = $this->tenant('borrado', ['status' => TenantStatus::CANCELLED, 'database_deleted_at' => now()]);

        $this->artisan('tenants:backup', ['--tenant' => [self::TEST_TENANT_ID, $deleted->id, 99999]])
            ->expectsOutput("Taller #{$deleted->id}: no existe o no tiene base para respaldar.")
            ->expectsOutput('Taller #99999: no existe o no tiene base para respaldar.')
            ->assertExitCode(1);

        $this->assertCount(1, $this->dumps);
        $this->assertEmpty(preg_grep('#central\.sql\.gz$#', Storage::disk('backups')->allFiles()));
    }

    public function test_an_upload_that_fails_is_a_failure(): void
    {
        // Donde va el volcado ya hay una carpeta: el disco (sin `throw`) no puede escribir el archivo y `writeStream`
        // devuelve false, sin excepción.
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(3, 0, 0));
        (new Filesystem)->ensureDirectoryExists("{$this->root}/roto/2026-12-01-030000/tenant-".self::TEST_TENANT_ID.'/database.sql.gz');
        config([
            'filesystems.disks.roto' => ['driver' => 'local', 'root' => "{$this->root}/roto", 'throw' => false],
            'backup.disk' => 'roto',
        ]);

        $this->artisan('tenants:backup', ['--tenant' => [self::TEST_TENANT_ID]])
            ->expectsOutput('Taller #'.self::TEST_TENANT_ID.' (Taller de prueba): falló el respaldo. El detalle está en el log.')
            ->assertExitCode(1);
    }

    public function test_it_runs_every_day_at_three(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'tenants:backup'));

        $this->assertCount(1, $events);
        $this->assertSame('0 3 * * *', $events->first()->expression);
        $this->assertTrue($events->first()->withoutOverlapping);
    }

    private function fakeMysqldump(?string $failFor = null): void
    {
        $this->dumps = [];

        Process::fake(function (PendingProcess $process) use ($failFor) {
            $command = $process->command;
            $options = file_get_contents(Str::after($command[1], '--defaults-extra-file='));
            $this->dumps[] = ['command' => $command, 'options' => $options];

            $database = end($command);

            if ($database === $failFor) {
                return Process::result(errorOutput: 'mysqldump: Got error: 1045: Access denied', exitCode: 2);
            }

            $result = collect($command)->first(fn (string $part) => str_starts_with($part, '--result-file='));
            file_put_contents(Str::after($result, '--result-file='), "-- volcado de {$database}");

            return Process::result();
        });
    }

    private function tenant(string $name, array $attributes = []): Tenant
    {
        return Tenant::create([
            'name' => "Taller {$name}",
            'domain' => "{$name}.localhost",
            'database' => "synctaller_{$name}",
            ...$attributes,
        ]);
    }

    /**
     * @return list<string>
     */
    private function workDirs(): array
    {
        return is_dir($dir = storage_path('app/backup-tmp')) ? (new Filesystem)->directories($dir) : [];
    }

    private function writeFile(string $path, string $contents): void
    {
        $file = "{$this->root}/{$path}";
        (new Filesystem)->ensureDirectoryExists(dirname($file));
        file_put_contents($file, $contents);
    }

    private function gunzip(string $path): string
    {
        return gzdecode(Storage::disk('backups')->get($path));
    }

    /**
     * @return array<string, string> ruta relativa => contenido
     */
    private function untar(string $path): array
    {
        $file = "{$this->root}/".Str::random(8).'.tar.gz';
        file_put_contents($file, Storage::disk('backups')->get($path));

        $contents = [];

        foreach (new \RecursiveIteratorIterator(new PharData($file)) as $entry) {
            $relative = str_replace('\\', '/', Str::after($entry->getPathname(), '.tar.gz/'));
            $contents[$relative] = file_get_contents($entry->getPathname());
        }

        ksort($contents);

        return $contents;
    }
}
