<?php

namespace Tests\Feature\BankAccounts;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Permission;
use App\Models\Role;
use Tests\Feature\Parts\PartsTestCase;

/**
 * Cuentas bancarias del taller (CON-01, historial 2.188, reglas 6.48). Configurarlas es solo del administrador; el
 * cajero las consulta. Banco y número no se repiten, sin distinguir mayúsculas ni espacios de más.
 */
class BankAccountTest extends PartsTestCase
{
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Itaú corriente',
            'bank_name' => 'Banco Itaú',
            'account_type' => 'checking',
            'account_number' => '700-123456',
            ...$overrides,
        ];
    }

    public function test_the_administrator_registers_lists_and_shows_bank_accounts(): void
    {
        $this->actingAsAdmin();

        $created = $this->postJson('/api/bank-accounts', $this->payload([
            'name' => '  Itaú   corriente ',
            'bank_name' => ' Banco  Itaú',
            'holder_name' => 'Taller Ejemplo S.A.',
            'notes' => 'Cuenta para cobros con tarjeta.',
        ]))->assertCreated()->json('data');

        $this->assertSame('Itaú corriente', $created['name']);
        $this->assertSame('Banco Itaú', $created['bank_name']);
        $this->assertSame('checking', $created['account_type']);
        $this->assertSame('700-123456', $created['account_number']);
        $this->assertSame('Taller Ejemplo S.A.', $created['holder_name']);
        $this->assertTrue($created['is_active']);

        $this->postJson('/api/bank-accounts', $this->payload([
            'name' => 'Continental ahorro',
            'bank_name' => 'Banco Continental',
            'account_type' => 'savings',
            'account_number' => '12.345.678',
            'is_active' => false,
        ]))->assertCreated()->assertJsonPath('data.holder_name', null)->assertJsonPath('data.is_active', false);

        // Activas primero; después por nombre.
        $this->getJson('/api/bank-accounts')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('data.0.name', 'Itaú corriente')
            ->assertJsonPath('data.1.name', 'Continental ahorro');

        $this->getJson('/api/bank-accounts?search=continental')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/bank-accounts?search=700-12')->assertOk()->assertJsonPath('data.0.id', $created['id']);
        $this->getJson('/api/bank-accounts?is_active=0')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Continental ahorro');

        $this->getJson("/api/bank-accounts/{$created['id']}")
            ->assertOk()
            ->assertJsonPath('data.notes', 'Cuenta para cobros con tarjeta.');
    }

    public function test_editing_deactivating_and_auditing(): void
    {
        $this->actingAsAdmin();
        $id = $this->postJson('/api/bank-accounts', $this->payload())->assertCreated()->json('data.id');

        $this->patchJson("/api/bank-accounts/{$id}", ['name' => 'Itaú principal', 'holder_name' => 'Juan Pérez'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Itaú principal')
            ->assertJsonPath('data.holder_name', 'Juan Pérez')
            ->assertJsonPath('data.account_number', '700-123456');

        $this->patchJson("/api/bank-accounts/{$id}", ['is_active' => false, 'holder_name' => null])
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.holder_name', null);

        $logs = AuditLog::where('auditable_type', 'bank_account')->where('auditable_id', $id)->orderBy('id')->get();

        $this->assertSame(['created', 'updated', 'updated'], $logs->pluck('event')->map(fn ($event) => $event->value ?? $event)->all());
        $this->assertSame('Itaú principal', $logs[1]->new_values['name']);
        $this->assertSame('Itaú corriente', $logs[1]->old_values['name']);
    }

    public function test_bank_and_number_are_unique_ignoring_case_and_extra_spaces(): void
    {
        $this->actingAsAdmin();
        $id = $this->postJson('/api/bank-accounts', $this->payload())->assertCreated()->json('data.id');

        $this->postJson('/api/bank-accounts', $this->payload([
            'name' => 'Otra',
            'bank_name' => ' banco   ITAÚ ',
            'account_number' => '700-123456',
        ]))->assertStatus(409)->assertJsonPath('error_code', 'BANK_ACCOUNT_DUPLICATED');

        $this->postJson('/api/bank-accounts', $this->payload(['name' => 'Otra', 'bank_name' => 'BANCO ITAú']))
            ->assertStatus(409);

        // El mismo número en otro banco sí.
        $other = $this->postJson('/api/bank-accounts', $this->payload(['name' => 'Otra', 'bank_name' => 'Banco GNB']))
            ->assertCreated()
            ->json('data.id');

        // Editar a banco y número de otra cuenta choca; repetir los propios, no.
        $this->patchJson("/api/bank-accounts/{$other}", ['bank_name' => 'banco itaú'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'BANK_ACCOUNT_DUPLICATED');
        $this->patchJson("/api/bank-accounts/{$id}", ['bank_name' => 'Banco Itaú', 'account_number' => '700-123456'])
            ->assertOk();

        $this->assertSame(2, BankAccount::count());
    }

    public function test_validation(): void
    {
        $this->actingAsAdmin();
        $id = $this->postJson('/api/bank-accounts', $this->payload())->assertCreated()->json('data.id');

        $this->postJson('/api/bank-accounts', [])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonPath('errors.name.0', 'El nombre de la cuenta es obligatorio.')
            ->assertJsonPath('errors.bank_name.0', 'El banco es obligatorio.')
            ->assertJsonPath('errors.account_type.0', 'El tipo de cuenta es obligatorio.')
            ->assertJsonPath('errors.account_number.0', 'El número de cuenta es obligatorio.');

        $this->postJson('/api/bank-accounts', $this->payload(['account_number' => '999']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Ya existe una cuenta con ese nombre.');

        $this->postJson('/api/bank-accounts', $this->payload(['name' => 'B', 'account_type' => 'credit']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.account_type.0', 'El tipo de cuenta debe ser checking o savings.');

        $this->postJson('/api/bank-accounts', $this->payload(['name' => 'B', 'account_number' => '700 123/4']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.account_number.0', 'El número de cuenta solo admite letras, números, guiones y puntos.');

        $this->postJson('/api/bank-accounts', $this->payload(['name' => 'B', 'bank_name' => 'Banco <script>']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.bank_name.0', 'El banco contiene caracteres no permitidos.');

        $this->postJson('/api/bank-accounts', $this->payload([
            'name' => str_repeat('a', 81),
            'account_number' => str_repeat('1', 51),
            'holder_name' => str_repeat('a', 151),
            'notes' => str_repeat('a', 1001),
        ]))->assertUnprocessable()->assertJsonValidationErrors(['name', 'account_number', 'holder_name', 'notes']);

        // En la edición los campos son opcionales, pero no se vacían.
        $this->patchJson("/api/bank-accounts/{$id}", ['bank_name' => ''])
            ->assertUnprocessable()
            ->assertJsonPath('errors.bank_name.0', 'El banco es obligatorio.');
        $this->patchJson("/api/bank-accounts/{$id}", ['name' => 'Itaú corriente'])->assertOk();

        $this->getJson('/api/bank-accounts?per_page=101')->assertUnprocessable();
    }

    public function test_the_administrator_deletes_a_bank_account(): void
    {
        $this->actingAsAdmin();
        $id = $this->postJson('/api/bank-accounts', $this->payload())->json('data.id');

        $this->deleteJson("/api/bank-accounts/{$id}")->assertOk();

        $this->assertNull(BankAccount::find($id));
        $this->assertTrue(AuditLog::where('auditable_type', 'bank_account')->where('auditable_id', $id)->where('event', 'deleted')->exists());
        $this->getJson("/api/bank-accounts/{$id}")->assertNotFound();
    }

    public function test_permissions_by_role(): void
    {
        $account = BankAccount::create($this->payload());

        $this->actingAsRole('cajero');
        $this->getJson('/api/bank-accounts')->assertOk();
        $this->getJson("/api/bank-accounts/{$account->id}")->assertOk();
        $this->postJson('/api/bank-accounts', $this->payload(['name' => 'Otra', 'account_number' => '1']))->assertForbidden();
        $this->patchJson("/api/bank-accounts/{$account->id}", ['name' => 'Otra'])->assertForbidden();
        $this->deleteJson("/api/bank-accounts/{$account->id}")->assertForbidden();

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/bank-accounts')->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
            $this->getJson("/api/bank-accounts/{$account->id}")->assertForbidden();
            $this->postJson('/api/bank-accounts', $this->payload(['name' => 'Otra']))->assertForbidden();
        }

        $this->assertSame('Itaú corriente', $account->fresh()->name);
    }

    /**
     * La migración da los permisos a los roles de un taller ya creado, según la matriz; se revierte y repetirla no
     * duplica nada.
     */
    public function test_the_migration_applies_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000104_add_bank_account_permissions.php');
        $role = fn (string $name) => Role::findByName($name, 'api')->fresh()->permissions->pluck('name');
        $all = ['bank-accounts.index', 'bank-accounts.show', 'bank-accounts.store', 'bank-accounts.update', 'bank-accounts.destroy'];

        $migration->down();
        $this->assertSame(0, Permission::whereIn('name', $all)->count());

        $migration->up();
        $migration->up();

        $this->assertSame(5, Permission::whereIn('name', $all)->count());
        $this->assertEqualsCanonicalizing($all, $role('administrador')->intersect($all)->values()->all());
        $this->assertEqualsCanonicalizing(['bank-accounts.index', 'bank-accounts.show'], $role('cajero')->intersect($all)->values()->all());

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $name) {
            $this->assertTrue($role($name)->intersect($all)->isEmpty(), $name);
        }
    }
}
