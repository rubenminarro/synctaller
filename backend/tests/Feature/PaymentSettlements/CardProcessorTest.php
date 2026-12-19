<?php

namespace Tests\Feature\PaymentSettlements;

use App\Models\AuditLog;
use App\Models\CardProcessor;
use App\Models\Permission;
use App\Models\Role;
use Tests\Feature\Parts\PartsTestCase;

/**
 * Procesadoras de tarjeta (CON-02b, historial 2.194, regla 8 del diseño de CON-02): nombre único, RUC opcional con
 * dígito verificador (V10); configurarlas es solo del administrador y el cajero las consulta (P-3).
 */
class CardProcessorTest extends PartsTestCase
{
    public function test_the_administrator_manages_the_processors(): void
    {
        $this->actingAsAdmin();

        $processor = $this->postJson('/api/card-processors', ['name' => '  Bancard   S.A. ', 'tax_id' => '80012345-0', 'notes' => 'Débito y crédito.'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Bancard S.A.')
            ->assertJsonPath('data.tax_id', '80012345-0')
            ->assertJsonPath('data.is_active', true)
            ->json('data');

        $this->postJson('/api/card-processors', ['name' => 'Bancard S.A.'])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->postJson('/api/card-processors', ['name' => 'Pagopar', 'tax_id' => '80012345-7'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.tax_id.0', 'El dígito verificador del RUC no es correcto.');
        $this->postJson('/api/card-processors', ['name' => 'Pagopar', 'tax_id' => '1234567'])->assertUnprocessable()->assertJsonValidationErrors(['tax_id']);
        $this->postJson('/api/card-processors', [])->assertUnprocessable()->assertJsonValidationErrors(['name']);

        $this->patchJson("/api/card-processors/{$processor['id']}", ['is_active' => false, 'tax_id' => ''])
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.tax_id', null);
        $this->patchJson("/api/card-processors/{$processor['id']}", ['name' => 'Bancard S.A.'])->assertOk();

        $this->getJson('/api/card-processors?is_active=0')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson('/api/card-processors?search=banc')->assertOk()->assertJsonPath('data.0.id', $processor['id']);
        $this->getJson("/api/card-processors/{$processor['id']}")->assertOk()->assertJsonPath('data.notes', 'Débito y crédito.');
        $this->assertTrue(AuditLog::where('auditable_type', 'card_processor')->where('auditable_id', $processor['id'])->where('event', 'updated')->exists());

        // Sin liquidaciones se elimina; con liquidaciones, CardSettlementTest comprueba CARD_PROCESSOR_IN_USE.
        $this->deleteJson("/api/card-processors/{$processor['id']}")->assertOk();
        $this->assertNull(CardProcessor::find($processor['id']));
    }

    public function test_permissions_by_role(): void
    {
        $this->actingAsAdmin();
        $processor = CardProcessor::create(['name' => 'Bancard']);

        $this->actingAsRole('cajero');
        $this->getJson('/api/card-processors')->assertOk();
        $this->getJson("/api/card-processors/{$processor->id}")->assertOk();
        $this->postJson('/api/card-processors', ['name' => 'Pagopar'])->assertForbidden();
        $this->patchJson("/api/card-processors/{$processor->id}", ['is_active' => false])->assertForbidden();
        $this->deleteJson("/api/card-processors/{$processor->id}")->assertForbidden();

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/card-processors')->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
            $this->getJson("/api/card-processors/{$processor->id}")->assertForbidden();
            $this->postJson('/api/card-processors', ['name' => 'Pagopar'])->assertForbidden();
        }

        $this->assertTrue($processor->fresh()->is_active);
    }

    /**
     * La migración da los permisos a los roles de un taller ya creado, según la matriz; se revierte y repetirla no
     * duplica nada.
     */
    public function test_the_migration_applies_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000109_add_card_processor_permissions.php');
        $role = fn (string $name) => Role::findByName($name, 'api')->fresh()->permissions->pluck('name');
        $all = ['card-processors.index', 'card-processors.show', 'card-processors.store', 'card-processors.update', 'card-processors.destroy'];

        $migration->down();
        $this->assertSame(0, Permission::whereIn('name', $all)->count());

        $migration->up();
        $migration->up();

        $this->assertSame(5, Permission::whereIn('name', $all)->count());
        $this->assertEqualsCanonicalizing($all, $role('administrador')->intersect($all)->values()->all());
        $this->assertEqualsCanonicalizing(['card-processors.index', 'card-processors.show'], $role('cajero')->intersect($all)->values()->all());

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $name) {
            $this->assertTrue($role($name)->intersect($all)->isEmpty(), $name);
        }
    }
}
