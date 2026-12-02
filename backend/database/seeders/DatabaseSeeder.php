<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Siembra completa para desarrollo y tests: roles y permisos, el catálogo inicial y la demo (historial 2.116). En un
 * taller comercial de producción la demo se niega a correr (DemoSeeder); ahí se usa `tenants:seed --catalog`.
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * En el taller activo o, sin él, en el registrado con la base que se siembra (SeedingTenant, deuda #23).
     */
    public function run(): void
    {
        SeedingTenant::run(fn () => $this->call([
            RolesAndPermissionsSeeder::class,
            CatalogSeeder::class,
            DemoSeeder::class,
        ]));
    }
}
