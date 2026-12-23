<?php

namespace Tests\Feature\Access;

use App\Enums\OperationApprovalStatus;
use App\Enums\SensitiveOperation;
use App\Models\OperationApproval;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Parts\PartsTestCase;

/**
 * VAL-03 (docs/diseno-val.md): los permisos de cada endpoint contra la matriz de SEG-01 (docs/matriz-permisos.md). La
 * matriz está como dato en `tests/Fixtures/permission-matrix.php`.
 */
class EndpointPermissionTest extends PartsTestCase
{
    /**
     * Los roles del taller además del administrador, que pasa todo por `Gate::before`.
     */
    private const ROLES = ['recepcionista', 'jefe-taller', 'cajero', 'deposito', 'mechanic'];

    /**
     * Las únicas rutas de `/api` sin `permission:`, cada una con su motivo. Una ruta nueva sin permiso hace fallar el
     * test: se le agrega el permiso o se la suma acá, con el motivo.
     */
    private const WITHOUT_PERMISSION = [
        'POST api/login' => 'Pública: es la que autentica',
        'GET|HEAD api/branding' => 'Pública: el login muestra el logo antes de autenticar',
        'POST api/logout' => 'Del propio usuario: revoca su token',
        'GET|HEAD api/me' => 'Del propio usuario: hidrata la sesión',
        'GET|HEAD api/me/notifications' => 'Del propio usuario: su bandeja',
        'POST api/me/notifications/read-all' => 'Del propio usuario: su bandeja',
        'PATCH api/me/notifications/{notification}/read' => 'Del propio usuario: su bandeja',
        'GET|HEAD api/me/preferences' => 'Del propio usuario: sus preferencias',
        'PATCH api/me/preferences' => 'Del propio usuario: sus preferencias',
        'DELETE api/me/preferences' => 'Del propio usuario: sus preferencias',
        'GET|HEAD api/cash-sessions/current' => 'Del propio usuario: su sesión de caja abierta, o ninguna',
        'POST api/operation-approvals/{operationApproval}/approve' => 'El servicio exige el approve-* de la operación',
        'POST api/operation-approvals/{operationApproval}/reject' => 'El servicio exige el approve-* de la operación',
        'POST api/operation-approvals/{operationApproval}/withdraw' => 'Solo el que la pidió retira su solicitud',
    ];

    /**
     * @return array<string, list<string>>
     */
    private function matrix(): array
    {
        return require base_path('tests/Fixtures/permission-matrix.php');
    }

    /**
     * Las rutas de `/api` con su clave (`MÉTODOS uri`) y los permisos que exige su middleware (`permission:a|b`).
     *
     * @return array<string, array{route: Route, permissions: list<string>}>
     */
    private function apiRoutes(): array
    {
        $routes = [];

        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/')) {
                continue;
            }

            $permissions = collect($route->gatherMiddleware())
                ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'permission:'))
                ->flatMap(fn (string $middleware) => explode('|', explode(',', substr($middleware, strlen('permission:')))[0]))
                ->values()
                ->all();

            $routes[implode('|', $route->methods()).' '.$route->uri()] = ['route' => $route, 'permissions' => $permissions];
        }

        return $routes;
    }

    /**
     * La URL de la ruta con `1` en cada parámetro, o el primer valor admitido si la ruta lo restringe (`whereIn`).
     */
    private function url(Route $route): string
    {
        return '/'.preg_replace_callback('/\{(\w+)\??\}/', function (array $match) use ($route) {
            $pattern = $route->wheres[$match[1]] ?? null;

            return $pattern === null || preg_match("#^(?:{$pattern})$#", '1') ? '1' : explode('|', trim($pattern, '()'))[0];
        }, $route->uri());
    }

    /**
     * Las rutas de anulación financiera: `.cancel` en la matriz, que no recibe ningún rol del taller.
     *
     * @return array<string, array{route: Route, permissions: list<string>}>
     */
    private function financialCancellations(): array
    {
        $matrix = $this->matrix();

        return array_filter($this->apiRoutes(), fn (array $route) => $route['permissions'] !== []
            && collect($route['permissions'])->every(fn (string $permission) => str_ends_with($permission, '.cancel')
                && array_key_exists($permission, $matrix) && $matrix[$permission] === []));
    }

    public function test_the_seeded_roles_match_the_matrix(): void
    {
        $assigned = collect(self::ROLES)->mapWithKeys(fn (string $role) => [
            $role => Role::findByName($role, 'api')->permissions->pluck('name')->all(),
        ]);

        foreach ($this->matrix() as $permission => $roles) {
            $this->assertTrue(Permission::where('name', $permission)->where('guard_name', 'api')->exists(), "El permiso {$permission} de la matriz no existe.");

            foreach (self::ROLES as $role) {
                $this->assertSame(
                    in_array($role, $roles, true),
                    in_array($permission, $assigned[$role], true),
                    in_array($role, $roles, true)
                        ? "La matriz le da {$permission} a {$role} y el rol no lo tiene."
                        : "El rol {$role} tiene {$permission} y la matriz no se lo da."
                );
            }
        }
    }

    public function test_every_api_route_requires_an_existing_permission_except_the_listed_ones(): void
    {
        $routes = $this->apiRoutes();
        $existing = Permission::where('guard_name', 'api')->pluck('name')->flip();

        $without = array_keys(array_filter($routes, fn (array $route) => $route['permissions'] === []));
        sort($without);
        $listed = array_keys(self::WITHOUT_PERMISSION);
        sort($listed);

        $this->assertSame($listed, $without, 'Las rutas sin permiso no son las de la lista.');

        // Con el administrador un nombre mal escrito no se nota: pasa todo por Gate::before.
        foreach ($routes as $key => $route) {
            foreach ($route['permissions'] as $permission) {
                $this->assertTrue($existing->has($permission), "{$key} exige {$permission}, que no existe.");
            }
        }

        $this->assertGreaterThan(300, count($routes));
    }

    /**
     * Cada rol recibe 403 en cada ruta cuyo permiso no tiene, también en las que no son de la matriz. Sin resolver los
     * modelos de la ruta: con un id inexistente, la ruta respondería 404 antes de mirar el permiso.
     */
    public function test_each_role_is_forbidden_every_route_it_has_no_permission_for(): void
    {
        $this->withoutMiddleware(SubstituteBindings::class);
        $routes = array_filter($this->apiRoutes(), fn (array $route) => $route['permissions'] !== []);
        $checked = 0;

        foreach (self::ROLES as $role) {
            $user = $this->actingAsRole($role);

            foreach ($routes as $key => $route) {
                if (collect($route['permissions'])->contains(fn (string $permission) => $user->can($permission))) {
                    continue;
                }

                $method = collect($route['route']->methods())->first(fn (string $method) => $method !== 'HEAD');
                $response = $this->json($method, $this->url($route['route']));

                $this->assertSame(403, $response->status(), "{$role} en {$key}: {$response->status()}.");
                $this->assertSame('FORBIDDEN', $response->json('error_code'), "{$role} en {$key}.");
                $checked++;
            }
        }

        $this->assertGreaterThan(1000, $checked);
    }

    /**
     * Registrar no es anular (regla 1 de la matriz): ningún rol del taller, tampoco el que registra el documento, pasa
     * por una anulación financiera.
     */
    public function test_only_the_administrator_reaches_the_financial_cancellations(): void
    {
        $this->withoutMiddleware(SubstituteBindings::class);
        $cancellations = $this->financialCancellations();

        $this->assertArrayHasKey('POST api/invoices/{invoice}/cancel', $cancellations);
        $this->assertArrayHasKey('POST api/payments/{payment}/cancel', $cancellations);
        $this->assertArrayHasKey('POST api/payment-batches/{paymentBatch}/cancel', $cancellations);
        $this->assertArrayHasKey('POST api/client-refunds/{clientRefund}/cancel', $cancellations);
        $this->assertCount(16, $cancellations, implode("\n", array_keys($cancellations)));

        foreach (self::ROLES as $role) {
            $this->actingAsRole($role);

            foreach ($cancellations as $key => $route) {
                $this->postJson($this->url($route['route']), ['reason' => 'Prueba de VAL-03'])
                    ->assertForbidden()
                    ->assertJsonPath('error_code', 'FORBIDDEN');
            }
        }

        $admin = $this->actingAsAdmin();
        foreach ($cancellations as $route) {
            foreach ($route['permissions'] as $permission) {
                $this->assertTrue($admin->can($permission));
            }
        }
    }

    /**
     * Nadie aprueba ni rechaza su propia solicitud (regla 2 de la matriz, SEG-04), en ninguna de las operaciones
     * sensibles, aunque sea administrador. El control está antes de tocar el documento, así que basta la solicitud.
     */
    public function test_nobody_decides_their_own_request_in_any_sensitive_operation(): void
    {
        $requester = $this->actingAsAdmin();
        $other = $this->actingAsAdmin();
        $cashier = $this->actingAsRole('cajero');

        $this->assertCount(9, SensitiveOperation::cases());

        foreach (SensitiveOperation::cases() as $operation) {
            $model = $operation->modelClass();
            $approval = OperationApproval::create([
                'operation' => $operation,
                'approvable_type' => (new $model)->getMorphClass(),
                'approvable_id' => 1,
                'status' => OperationApprovalStatus::PENDING,
                'requested_by' => $requester->id,
                'requested_at' => now(),
                'reason' => 'Prueba de VAL-03',
                'amount' => '1000.00',
            ]);

            Sanctum::actingAs($requester);
            $this->postJson("/api/operation-approvals/{$approval->id}/approve")
                ->assertForbidden()
                ->assertJsonPath('error_code', 'OPERATION_APPROVAL_SELF');
            $this->postJson("/api/operation-approvals/{$approval->id}/reject", ['notes' => 'La rechazo yo'])
                ->assertForbidden()
                ->assertJsonPath('error_code', 'OPERATION_APPROVAL_SELF');

            // Sin el approve-* de la operación, nadie la decide.
            Sanctum::actingAs($cashier);
            $this->postJson("/api/operation-approvals/{$approval->id}/approve")
                ->assertForbidden()
                ->assertJsonPath('error_code', 'FORBIDDEN');

            $this->assertSame(OperationApprovalStatus::PENDING, $approval->fresh()->status, $operation->value);

            // A otro usuario con el permiso el control no lo frena. La solicitud apunta a un documento que no existe, así
            // que la respuesta no es 200: la decisión completa, con documento real, la prueban los tests de SEG-04.
            Sanctum::actingAs($other);
            $response = $this->postJson("/api/operation-approvals/{$approval->id}/reject", ['notes' => 'La rechaza otro']);
            $this->assertNotSame(403, $response->status(), "{$operation->value}: {$response->json('error_code')}");
        }
    }
}
