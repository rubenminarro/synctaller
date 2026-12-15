<?php

namespace App\Console\Commands;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Multitenancy\TenantRuntime;
use App\Support\InitialPassword;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Siembra el catálogo inicial y, en un taller demo, los datos de ejemplo (historial 2.116; reglas 6.35).
 *
 * `--catalog` resincroniza el catálogo: agrega lo que falta y nunca modifica ni borra lo que el taller cambió
 * (CatalogSeeder). Sin `--tenant` recorre los talleres activos y suspendidos, como `tenants:migrate`.
 *
 * `--demo` siembra el catálogo y la demo. Exige `--tenant` y solo acepta talleres marcados como demo (`tenants.is_demo`),
 * en cualquier entorno: nunca se recorre en bloque ni cae sobre un taller comercial. Los usuarios de ejemplo nuevos
 * reciben una contraseña aleatoria que se muestra una sola vez; los que ya existían conservan la suya.
 *
 * Un taller que falla no corta a los demás; el comando termina con código 1. Al terminar deja el taller que estaba
 * activo, o ninguno.
 */
class SeedTenants extends Command
{
    protected $signature = 'tenants:seed
        {--tenant=* : Id del taller (se puede repetir). Sin la opción, todos los activos y suspendidos (solo con --catalog)}
        {--catalog : Agrega lo que falta del catálogo inicial}
        {--demo : Siembra el catálogo y los datos de ejemplo, solo en un taller demo}';

    protected $description = 'Siembra el catálogo inicial de los talleres, o la demo en un taller de demostración';

    private const SEEDABLE = [TenantStatus::ACTIVE, TenantStatus::SUSPENDED];

    private const LOCK_SECONDS = 3600;

    public function handle(): int
    {
        $ids = array_map('intval', $this->option('tenant'));
        $demo = (bool) $this->option('demo');

        if (! $demo && ! $this->option('catalog')) {
            $this->error('Indicar qué sembrar: --catalog o --demo.');

            return self::FAILURE;
        }

        if ($demo && $ids === []) {
            $this->error('La demo se siembra solo en los talleres que se indican con --tenant.');

            return self::FAILURE;
        }

        $tenants = Tenant::query()
            ->whereIn('status', self::SEEDABLE)
            ->when($ids !== [], fn ($query) => $query->whereKey($ids))
            ->orderBy('id')
            ->get();

        $failed = false;

        foreach (array_diff($ids, $tenants->modelKeys()) as $id) {
            $this->error("Taller #{$id}: no existe o no se siembra en su estado.");
            $failed = true;
        }

        if ($tenants->isEmpty() && $ids === []) {
            $this->info('No hay talleres para sembrar.');
        }

        if ($demo) {
            foreach ($tenants->reject(fn (Tenant $tenant) => $tenant->is_demo) as $tenant) {
                $this->error("Taller #{$tenant->id} ({$tenant->name}): no es de demostración, no recibe datos de ejemplo.");
            }

            $failed = $failed || $tenants->contains(fn (Tenant $tenant) => ! $tenant->is_demo);
            $tenants = $tenants->filter(fn (Tenant $tenant) => $tenant->is_demo);
        }

        $previous = Tenant::current();

        // El lock se toma sin taller activo: con uno, la cache tendría su prefijo (`tenant:{id}:`) y otra corrida no lo vería.
        Tenant::forgetCurrent();

        try {
            foreach ($tenants as $tenant) {
                $failed = ! $this->seedTenant($tenant, $demo) || $failed;
            }
        } finally {
            $previous === null ? Tenant::forgetCurrent() : $previous->makeCurrent();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    public static function lockKey(Tenant $tenant): string
    {
        return "tenants:seed:{$tenant->id}";
    }

    /**
     * Siembra el catálogo y, si se pide, la demo con una contraseña nueva para sus usuarios. Lo usa también el alta.
     *
     * @return array{created: int, adopted: int, demo_password: string|null}
     */
    public static function seedCurrent(Command $command, bool $demo): array
    {
        $catalog = self::runSeeder(CatalogSeeder::class, $command);
        $password = null;

        if ($demo) {
            // Las facturas de ejemplo copian los datos del emisor (FAC-01): con la configuración del taller, no la del
            // .env de la instalación. En el alta, la configuración se acaba de escribir.
            if (Tenant::current() !== null) {
                app(TenantRuntime::class)->ensureReady();
            }

            $password = InitialPassword::generate();
            config(['seeding.demo_password' => $password]);

            try {
                self::runSeeder(DemoSeeder::class, $command);
            } finally {
                config(['seeding.demo_password' => null]);
            }
        }

        return $catalog->summary() + ['demo_password' => $password];
    }

    private function seedTenant(Tenant $tenant, bool $demo): bool
    {
        $label = "Taller #{$tenant->id} ({$tenant->name})";
        $lock = Cache::lock(self::lockKey($tenant), self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->error("{$label}: ya se está sembrando en otra corrida.");

            return false;
        }

        try {
            $tenant->makeCurrent();
            $result = self::seedCurrent($this, $demo);
        } catch (Throwable $e) {
            Log::error('Falló la siembra del taller.', ['tenant_id' => $tenant->id, 'exception' => $e->getMessage()]);
            $this->error("{$label}: falló la siembra: {$e->getMessage()}");

            return false;
        } finally {
            Tenant::forgetCurrent();
            $lock->release();
        }

        $this->info("{$label}: catálogo con {$result['created']} ítems nuevos y {$result['adopted']} adoptados.");

        if ($result['demo_password'] !== null) {
            $this->info("{$label}: datos de ejemplo sembrados.");
            $this->warn('Contraseña de los usuarios de ejemplo creados ahora, que no se vuelve a mostrar: '.InitialPassword::forConsole($result['demo_password']));
        }

        return true;
    }

    /**
     * @template T of Seeder
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private static function runSeeder(string $class, Command $command): Seeder
    {
        $seeder = app($class);
        $seeder->setContainer(app())->setCommand($command);
        $seeder->__invoke();

        return $seeder;
    }
}
