<?php

namespace Tests\Feature\Cash;

use App\Models\AuditLog;
use App\Models\CashRegister;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Parts\PartsTestCase;

/**
 * Cajas o puestos de cobro y sus usuarios autorizados (COB-01, historial 2.170, reglas 6.41). Configurarlas es solo del
 * administrador; el cajero las consulta. Los cambios de autorizados se auditan en la caja.
 */
class CashRegisterTest extends PartsTestCase
{
    private function user(string $role = 'cajero'): User
    {
        $current = auth()->user();
        $user = $this->actingAsRole($role);

        if ($current !== null) {
            Sanctum::actingAs($current);
        }

        return $user;
    }

    public function test_the_administrator_registers_lists_and_shows_cash_registers(): void
    {
        $this->actingAsAdmin();
        $cashier = $this->user();

        $created = $this->postJson('/api/cash-registers', [
            'name' => 'Caja mostrador',
            'user_ids' => [$cashier->id],
        ])->assertCreated()->json('data');

        $this->assertSame('Caja mostrador', $created['name']);
        $this->assertTrue($created['is_active']);
        $this->assertSame([$cashier->id], array_column($created['users'], 'id'));
        $this->assertSame('Test Cajero', $created['users'][0]['full_name']);

        $this->postJson('/api/cash-registers', ['name' => 'Caja taller', 'is_active' => false])
            ->assertCreated()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.users', []);

        $this->getJson('/api/cash-registers')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Caja mostrador')
            ->assertJsonPath('data.1.name', 'Caja taller');

        $this->getJson("/api/cash-registers/{$created['id']}")
            ->assertOk()
            ->assertJsonPath('data.users.0.id', $cashier->id);

        $this->assertTrue(CashRegister::find($created['id'])->authorizes($cashier));
    }

    public function test_editing_replaces_the_authorized_users_and_audits_the_change(): void
    {
        $this->actingAsAdmin();
        $first = $this->user();
        $second = $this->user();

        $id = $this->postJson('/api/cash-registers', ['name' => 'Caja 1', 'user_ids' => [$first->id]])
            ->assertCreated()
            ->json('data.id');

        $this->patchJson("/api/cash-registers/{$id}", ['name' => 'Caja principal', 'user_ids' => [$second->id]])
            ->assertOk()
            ->assertJsonPath('data.name', 'Caja principal')
            ->assertJsonPath('data.users.0.id', $second->id)
            ->assertJsonCount(1, 'data.users');

        $register = CashRegister::find($id);
        $this->assertFalse($register->authorizes($first));
        $this->assertTrue($register->authorizes($second));

        // Sin user_ids, la lista no cambia.
        $this->patchJson("/api/cash-registers/{$id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.users.0.id', $second->id);

        $logs = AuditLog::where('auditable_type', 'cash_register')->where('auditable_id', $id)->orderBy('id')->get();
        $userChanges = $logs->filter(fn (AuditLog $log) => isset($log->new_values['users']))->values();

        $this->assertCount(2, $userChanges);
        $this->assertSame([], $userChanges[0]->old_values['users']);
        $this->assertSame([$first->name], $userChanges[0]->new_values['users']);
        $this->assertSame([$first->name], $userChanges[1]->old_values['users']);
        $this->assertSame([$second->name], $userChanges[1]->new_values['users']);
        $this->assertTrue($logs->contains(fn (AuditLog $log) => ($log->new_values['name'] ?? null) === 'Caja principal'));

        // Quitar a todos los autorizados.
        $this->patchJson("/api/cash-registers/{$id}", ['user_ids' => []])->assertOk()->assertJsonPath('data.users', []);
    }

    public function test_validation(): void
    {
        $this->actingAsAdmin();
        $user = $this->user();
        $this->postJson('/api/cash-registers', ['name' => 'Caja 1'])->assertCreated();

        $this->postJson('/api/cash-registers', [])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonPath('errors.name.0', 'El nombre de la caja es obligatorio.');

        $this->postJson('/api/cash-registers', ['name' => 'Caja 1'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Ya existe una caja con ese nombre.');

        $this->postJson('/api/cash-registers', ['name' => str_repeat('a', 81)])->assertUnprocessable();

        $this->postJson('/api/cash-registers', ['name' => 'Caja 2', 'user_ids' => [999999]])
            ->assertUnprocessable()
            ->assertJsonPath('errors', fn (array $errors) => ($errors['user_ids.0'][0] ?? null) === 'Uno de los usuarios autorizados no existe.');

        $this->postJson('/api/cash-registers', ['name' => 'Caja 2', 'user_ids' => [$user->id, $user->id]])
            ->assertUnprocessable();

        // Renombrar a su propio nombre no choca con la unicidad.
        $id = CashRegister::where('name', 'Caja 1')->value('id');
        $this->patchJson("/api/cash-registers/{$id}", ['name' => 'Caja 1'])->assertOk();
    }

    public function test_the_administrator_deletes_a_cash_register(): void
    {
        $this->actingAsAdmin();
        $cashier = $this->user();
        $id = $this->postJson('/api/cash-registers', ['name' => 'Caja 1', 'user_ids' => [$cashier->id]])->json('data.id');

        $this->deleteJson("/api/cash-registers/{$id}")->assertOk();

        $this->assertNull(CashRegister::find($id));
        $this->assertSame(0, DB::table('cash_register_user')->where('cash_register_id', $id)->count());
        $this->getJson("/api/cash-registers/{$id}")->assertNotFound();
    }

    public function test_permissions_by_role(): void
    {
        $register = CashRegister::create(['name' => 'Caja 1']);

        $this->actingAsRole('cajero');
        $this->getJson('/api/cash-registers')->assertOk();
        $this->getJson("/api/cash-registers/{$register->id}")->assertOk();
        $this->postJson('/api/cash-registers', ['name' => 'Caja 2'])->assertForbidden();
        $this->patchJson("/api/cash-registers/{$register->id}", ['name' => 'Otra'])->assertForbidden();
        $this->deleteJson("/api/cash-registers/{$register->id}")->assertForbidden();

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/cash-registers')->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
            $this->getJson("/api/cash-registers/{$register->id}")->assertForbidden();
            $this->postJson('/api/cash-registers', ['name' => 'Caja 2'])->assertForbidden();
        }

        $this->assertSame('Caja 1', $register->fresh()->name);
    }

    /**
     * La migración da los permisos a los roles de un taller ya creado, según la matriz; se revierte y repetirla no
     * duplica nada.
     */
    public function test_the_migration_applies_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000090_add_cash_register_permissions.php');
        $role = fn (string $name) => Role::findByName($name, 'api')->fresh()->permissions->pluck('name');
        $all = ['cash-registers.index', 'cash-registers.show', 'cash-registers.store', 'cash-registers.update', 'cash-registers.destroy'];

        $migration->down();
        $this->assertSame(0, Permission::whereIn('name', $all)->count());

        $migration->up();
        $migration->up();

        $this->assertSame(5, Permission::whereIn('name', $all)->count());
        $this->assertEqualsCanonicalizing($all, $role('administrador')->intersect($all)->values()->all());
        $this->assertEqualsCanonicalizing(['cash-registers.index', 'cash-registers.show'], $role('cajero')->intersect($all)->values()->all());

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $name) {
            $this->assertTrue($role($name)->intersect($all)->isEmpty(), $name);
        }
    }
}
