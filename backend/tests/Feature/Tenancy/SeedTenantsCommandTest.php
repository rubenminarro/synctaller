<?php

namespace Tests\Feature\Tenancy;

use App\Enums\TenantStatus;
use App\Models\Brand;
use App\Models\Tenant;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * `tenants:seed` (historial 2.116; reglas 6.35): resincroniza el catálogo de los talleres y siembra la demo solo en un
 * taller marcado como demo. Cada test falla si se quita la protección que cubre.
 *
 * Como en TenantMigrateCommandTest, cada taller usa un archivo SQLite propio, migrado con `tenants:migrate`, que el test
 * borra al terminar; la transacción de los tests va en la conexión fija `sqlite` y la cache es la `database` de la
 * central, para que el lock sobreviva al cambio de taller.
 */
class SeedTenantsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['sqlite'];

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'database']);
        Tenant::forgetCurrent();
    }

    protected function tearDown(): void
    {
        Tenant::forgetCurrent();
        DB::purge(config('multitenancy.tenant_database_connection_name'));

        foreach ($this->files as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_catalog_resync_only_adds_what_is_missing_in_the_chosen_tenants(): void
    {
        $a = $this->tenant('a');
        $other = $this->tenant('otro');

        $this->artisan('tenants:seed', ['--catalog' => true, '--tenant' => [$a->id]])
            ->expectsOutputToContain("Taller #{$a->id} (Taller a): catálogo con 369 ítems nuevos y 0 adoptados.")
            ->assertSuccessful();

        $this->assertNull(Tenant::current(), 'Deja el taller que estaba activo: ninguno.');
        $this->assertSame(25, $this->in($a, fn () => Brand::count()));
        $this->assertSame(0, $this->in($other, fn () => Brand::count()), 'Solo el taller indicado.');

        $this->in($a, fn () => Brand::where('name', 'Toyota')->update(['name' => 'Toyota Motor']));

        $this->artisan('tenants:seed', ['--catalog' => true, '--tenant' => [$a->id]])
            ->expectsOutputToContain('catálogo con 0 ítems nuevos y 0 adoptados.')
            ->assertSuccessful();

        $this->assertSame(['Toyota Motor'], $this->in($a, fn () => Brand::where('name', 'like', 'Toyota%')->pluck('name')->all()));
    }

    public function test_without_tenant_it_goes_through_active_and_suspended_ones_only(): void
    {
        Tenant::query()->update(['status' => TenantStatus::CANCELLED]);
        $active = $this->tenant('activo');
        $suspended = $this->tenant('suspendido', ['status' => TenantStatus::SUSPENDED]);
        $cancelled = $this->tenant('baja', ['status' => TenantStatus::CANCELLED]);

        $this->artisan('tenants:seed', ['--catalog' => true])
            ->expectsOutputToContain("Taller #{$active->id}")
            ->expectsOutputToContain("Taller #{$suspended->id}")
            ->doesntExpectOutputToContain("Taller #{$cancelled->id}")
            ->assertSuccessful();

        $this->assertSame(0, $this->in($cancelled, fn () => Brand::count()));
    }

    public function test_it_requires_something_to_seed_and_an_explicit_tenant_for_the_demo(): void
    {
        $this->artisan('tenants:seed')
            ->expectsOutput('Indicar qué sembrar: --catalog o --demo.')
            ->assertFailed();

        $this->artisan('tenants:seed', ['--demo' => true])
            ->expectsOutput('La demo se siembra solo en los talleres que se indican con --tenant.')
            ->assertFailed();

        $this->artisan('tenants:seed', ['--catalog' => true, '--tenant' => [999]])
            ->expectsOutput('Taller #999: no existe o no se siembra en su estado.')
            ->assertFailed();
    }

    public function test_the_demo_is_refused_in_a_commercial_tenant_in_any_environment(): void
    {
        $commercial = $this->tenant('comercial');

        $this->artisan('tenants:seed', ['--demo' => true, '--tenant' => [$commercial->id]])
            ->expectsOutput("Taller #{$commercial->id} (Taller comercial): no es de demostración, no recibe datos de ejemplo.")
            ->assertFailed();

        $this->assertSame(0, $this->in($commercial, fn () => Brand::count()), 'Ni siquiera el catálogo.');
    }

    public function test_in_production_the_demo_seeder_only_runs_in_a_demo_tenant(): void
    {
        $this->app['env'] = 'production';
        $commercial = $this->tenant('comercial');

        try {
            DemoSeeder::ensureAllowed($commercial);
            $this->fail('Un taller comercial no recibe la demo en producción.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no es de demostración', $e->getMessage());
        }

        DemoSeeder::ensureAllowed($this->tenant('demo', ['is_demo' => true]));

        $this->app['env'] = 'testing';
        DemoSeeder::ensureAllowed($commercial);
        $this->addToAssertionCount(2);
    }

    public function test_while_seeding_the_demo_in_production_nothing_leaves_through_the_real_queue_or_mailer(): void
    {
        config(['queue.default' => 'database', 'mail.default' => 'resend']);
        // Un trabajo se despacha siempre dentro de un taller (RequireTenantForQueuedJobs).
        Tenant::findOrFail(self::TEST_TENANT_ID)->makeCurrent();

        DemoSeeder::withoutRealDelivery(function () {
            $this->assertSame('demo-discard', config('queue.default'));
            $this->assertSame('array', config('mail.default'));
            // La conexión descarta lo que recibe: no queda en la cola de la central.
            dispatch(fn () => throw new RuntimeException('No debería correr.'));
        });

        $this->assertSame(['database', 'resend'], [config('queue.default'), config('mail.default')]);
        $this->assertSame(0, DB::connection('central')->table('jobs')->count());
    }

    /**
     * Un taller con su base migrada.
     */
    private function tenant(string $name, array $attributes = []): Tenant
    {
        $path = database_path("testing-seed-{$name}.sqlite");

        if (file_exists($path)) {
            unlink($path);
        }

        touch($this->files[] = $path);

        $tenant = Tenant::create(['name' => "Taller {$name}", 'domain' => "{$name}.localhost", 'database' => $path]);

        // Se migra activo: `tenants:migrate` no recorre a los dados de baja.
        Artisan::call('tenants:migrate', ['--tenant' => [$tenant->id]]);
        $tenant->update($attributes);

        return $tenant;
    }

    private function in(Tenant $tenant, callable $callback): mixed
    {
        $tenant->makeCurrent();

        try {
            return $callback();
        } finally {
            Tenant::forgetCurrent();
        }
    }
}
