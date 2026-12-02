<?php

namespace Tests\Feature\Tenancy;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\UsesTenantDatabases;
use Tests\TestCase;

/**
 * El límite de intentos del login es de cada taller (C5, historial 2.117; reglas 6.34): bloquear un correo en un
 * taller no bloquea el mismo correo, desde la misma IP, en otro. El test falla si la clave del límite no lleva el id
 * del taller: con la cache `database` de la central (la de producción), el `RateLimiter` resuelto en el primer request
 * conserva el prefijo de ese taller en los siguientes (deuda #21) y los dos talleres compartirían el contador.
 *
 * Como en IdentifyTenantTest, cambiar de taller vuelve a conectar `tenant`: la transacción va en la conexión fija
 * `sqlite` y los datos de los talleres A y B quedan en sus archivos, así que el correo es distinto en cada ejecución.
 */
class LoginThrottleTenantsTest extends TestCase
{
    use RefreshDatabase;
    use UsesTenantDatabases;

    protected $connectionsToTransact = ['sqlite'];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'database',
            'auth.login_throttle' => ['max_attempts' => 5, 'max_attempts_per_ip' => 20, 'decay_seconds' => 60],
        ]);
        Tenant::forgetCurrent();
    }

    protected function tearDown(): void
    {
        Tenant::forgetCurrent();

        parent::tearDown();
    }

    public function test_locking_an_email_in_one_tenant_does_not_lock_it_in_another(): void
    {
        $email = Str::lower(Str::random(12)).'@test.local';
        $a = $this->tenantWithUser('a', $email);
        $b = $this->tenantWithUser('b', $email);
        Tenant::forgetCurrent();

        foreach (range(1, 5) as $attempt) {
            $this->postJson("http://{$a->domain}/api/login", ['email' => $email, 'password' => 'incorrecta'])->assertUnauthorized();
        }

        $this->postJson("http://{$a->domain}/api/login", ['email' => $email, 'password' => 'secreto123'])->assertStatus(429);
        $this->postJson("http://{$b->domain}/api/login", ['email' => $email, 'password' => 'secreto123'])->assertOk();
    }

    private function tenantWithUser(string $name, string $email): Tenant
    {
        $tenant = Tenant::create(['name' => "Taller {$name}", 'domain' => "{$name}.localhost", 'database' => $this->tenantDatabase($name)]);
        $tenant->makeCurrent();

        User::create([
            'name' => 'u_'.Str::random(10),
            'first_name' => 'Admin',
            'last_name' => 'Taller',
            'email' => $email,
            'password' => bcrypt('secreto123'),
        ])->assignRole('administrador');

        return $tenant;
    }
}
