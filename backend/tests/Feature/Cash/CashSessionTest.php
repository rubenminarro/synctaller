<?php

namespace Tests\Feature\Cash;

use App\Enums\CashSessionStatus;
use App\Exceptions\CashException;
use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\OperationApproval;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Parts\PartsTestCase;

/**
 * Sesiones de caja, movimientos manuales y cierre con arqueo (COB-02 a COB-04, historial 2.171, reglas 6.41). Operar
 * exige el permiso y figurar entre los autorizados de la caja; la sesión cerrada no cambia.
 */
class CashSessionTest extends PartsTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->actingAsAdmin();
    }

    /**
     * Un usuario del rol, sin cambiar quién está autenticado.
     */
    private function user(string $role = 'cajero'): User
    {
        $current = auth()->user();
        $user = $this->actingAsRole($role);
        Sanctum::actingAs($current);

        return $user;
    }

    private function register(string $name = 'Caja mostrador', array $users = [], bool $active = true): CashRegister
    {
        $register = CashRegister::create(['name' => $name, 'is_active' => $active]);
        $register->users()->sync(array_map(fn (User $user) => $user->id, $users ?: [$this->admin]));

        return $register;
    }

    private function open(CashRegister $register, int $amount = 100000)
    {
        return $this->postJson('/api/cash-sessions', ['cash_register_id' => $register->id, 'opening_amount' => $amount]);
    }

    private function movement(int $sessionId, string $type, int $amount)
    {
        return $this->postJson("/api/cash-sessions/{$sessionId}/movements", [
            'type' => $type,
            'amount' => $amount,
            'description' => 'Movimiento de prueba',
        ]);
    }

    public function test_opening_requires_an_active_authorized_register_without_another_session(): void
    {
        $register = $this->register(users: [$this->user()]);

        // El permiso solo no alcanza, también para el administrador.
        $this->open($register)->assertForbidden()->assertJsonPath('error_code', 'CASH_REGISTER_NOT_AUTHORIZED');

        $register->users()->attach($this->admin->id);

        $session = $this->open($register, 150000)
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'open')
            ->assertJsonPath('data.cash_register.name', 'Caja mostrador')
            ->assertJsonPath('data.opened_by.id', $this->admin->id)
            ->assertJsonPath('data.summary.expected_cash', '150000.00')
            ->json('data');

        $this->open($register)->assertStatus(409)->assertJsonPath('error_code', 'CASH_SESSION_ALREADY_OPEN');

        $inactive = $this->register('Caja taller', active: false);
        $this->open($inactive)->assertUnprocessable()->assertJsonPath('error_code', 'CASH_REGISTER_INACTIVE');

        $this->getJson('/api/cash-registers')
            ->assertOk()
            ->assertJsonPath('data.0.current_session.id', $session['id'])
            ->assertJsonPath('data.0.current_session.status.value', 'open')
            ->assertJsonPath('data.1.current_session', null);

        // Regla 3: no se desactiva con la sesión abierta; regla 5: con sesiones, no se elimina.
        $this->patchJson("/api/cash-registers/{$register->id}", ['is_active' => false])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'CASH_REGISTER_HAS_OPEN_SESSION');
        $this->deleteJson("/api/cash-registers/{$register->id}")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'CASH_REGISTER_IN_USE');

        $this->open($register)->assertStatus(409);
        $this->assertSame(1, CashSession::where('cash_register_id', $register->id)->count());

        $this->postJson('/api/cash-sessions', ['cash_register_id' => $register->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.opening_amount.0', 'El saldo inicial es obligatorio.');
        $this->postJson('/api/cash-sessions', ['cash_register_id' => 999999, 'opening_amount' => -1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cash_register_id', 'opening_amount']);
    }

    /**
     * La base garantiza una sola sesión sin cerrar por caja aunque el código no lo comprobara (regla 7).
     */
    public function test_the_database_allows_a_single_unclosed_session_per_register(): void
    {
        $register = $this->register();
        $attributes = [
            'cash_register_id' => $register->id,
            'status' => CashSessionStatus::OPEN,
            'open_register_id' => $register->id,
            'opening_amount' => 0,
            'opened_by' => $this->admin->id,
            'opened_at' => now(),
        ];

        CashSession::create($attributes);

        $this->expectException(UniqueConstraintViolationException::class);
        CashSession::create($attributes);
    }

    public function test_movements_count_in_the_expected_cash_and_are_cancelled_only_while_open(): void
    {
        $register = $this->register();
        $sessionId = $this->open($register, 100000)->assertCreated()->json('data.id');

        $income = $this->movement($sessionId, 'income', 50000)
            ->assertCreated()
            ->assertJsonPath('data.type.label', 'Ingreso')
            ->assertJsonPath('data.status.value', 'registered')
            ->assertJsonPath('data.created_by.id', $this->admin->id)
            ->json('data');
        $this->movement($sessionId, 'income', 10000)->assertCreated();
        $this->movement($sessionId, 'expense', 20000)->assertCreated();
        $this->movement($sessionId, 'withdrawal', 30000)->assertCreated();

        $this->postJson("/api/cash-movements/{$income['id']}/cancel", ['reason' => 'Cargado dos veces', 'reason_code' => 'duplicate'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.cancellation_reason_code.value', 'duplicate');
        $this->postJson("/api/cash-movements/{$income['id']}/cancel", ['reason' => 'Otra vez'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'CASH_MOVEMENT_NOT_CANCELLABLE');
        $this->postJson("/api/cash-movements/{$income['id']}/cancel", [])->assertJsonValidationErrors('reason');

        // 100.000 + 10.000 − 20.000 − 30.000 (el ingreso anulado no cuenta).
        $this->getJson("/api/cash-sessions/{$sessionId}")
            ->assertOk()
            ->assertJsonPath('data.summary.expected_cash', '60000.00')
            ->assertJsonPath('data.summary.breakdown.income', '10000.00')
            ->assertJsonPath('data.summary.breakdown.expense', '20000.00')
            ->assertJsonPath('data.summary.breakdown.withdrawal', '30000.00');

        $this->getJson("/api/cash-sessions/{$sessionId}/movements")->assertOk()->assertJsonCount(4, 'data');

        $this->movement($sessionId, 'other', 1000)->assertJsonValidationErrors('type');
        $this->postJson("/api/cash-sessions/{$sessionId}/movements", ['type' => 'income', 'amount' => 0])
            ->assertJsonValidationErrors(['amount', 'description']);

        $this->postJson("/api/cash-sessions/{$sessionId}/close", ['counted_cash' => 60000])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'closed');

        // Después del cierre (P-4): ni anular ni registrar; se corrige con un movimiento contrario en otra sesión.
        $other = CashMovement::where('cash_session_id', $sessionId)->where('type', 'expense')->first();
        $this->postJson("/api/cash-movements/{$other->id}/cancel", ['reason' => 'Error'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'CASH_MOVEMENT_NOT_CANCELLABLE');
        $this->movement($sessionId, 'income', 1000)->assertStatus(409)->assertJsonPath('error_code', 'CASH_SESSION_NOT_OPEN');
    }

    public function test_closing_without_difference_and_the_closed_session_does_not_change(): void
    {
        $register = $this->register();
        $sessionId = $this->open($register, 80000)->json('data.id');

        $closed = $this->postJson("/api/cash-sessions/{$sessionId}/close", ['counted_cash' => 80000])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'closed')
            ->assertJsonPath('data.expected_cash', '80000.00')
            ->assertJsonPath('data.counted_cash', '80000.00')
            ->assertJsonPath('data.difference', '0.00')
            ->assertJsonPath('data.closed_by.id', $this->admin->id)
            ->json('data');
        $this->assertNotNull($closed['closed_at']);

        $this->postJson("/api/cash-sessions/{$sessionId}/close", ['counted_cash' => 80000])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'CASH_SESSION_NOT_OPEN');

        $session = CashSession::find($sessionId);
        $this->assertNull($session->open_register_id);

        try {
            $session->update(['status' => CashSessionStatus::OPEN]);
            $this->fail('Una sesión cerrada no se reabre.');
        } catch (CashException $e) {
            $this->assertSame('CASH_SESSION_NOT_OPEN', $e->getErrorCode());
        }

        // Con la anterior cerrada, la caja se vuelve a abrir.
        $this->open($register)->assertCreated();
        $this->assertSame(2, CashSession::where('cash_register_id', $register->id)->count());
    }

    public function test_a_difference_needs_a_reason(): void
    {
        $sessionId = $this->open($this->register(), 50000)->json('data.id');

        $this->postJson("/api/cash-sessions/{$sessionId}/close", ['counted_cash' => 45000])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors('difference_reason');
        $this->postJson("/api/cash-sessions/{$sessionId}/close", ['counted_cash' => 45000, 'difference_reason' => '   '])
            ->assertJsonValidationErrors('difference_reason');
        $this->assertSame('open', CashSession::find($sessionId)->status->value);

        // D-16: sin tolerancia; sin la política de SEG-04, cierra directo.
        $this->postJson("/api/cash-sessions/{$sessionId}/close", ['counted_cash' => 45000, 'difference_reason' => 'Faltan 5.000'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'closed')
            ->assertJsonPath('data.difference', '-5000.00')
            ->assertJsonPath('data.difference_reason', 'Faltan 5.000');
    }

    /**
     * COB-04 y SEG-04: con la política en `second_user`, la diferencia que alcanza el monto mínimo deja la sesión en
     * `closing` sin operaciones; rechazar o retirar la vuelve a abrir sin el conteo (P-2) y aprobar la cierra.
     */
    public function test_a_difference_over_the_threshold_waits_for_another_user(): void
    {
        $approver = $this->actingAsAdmin();
        Sanctum::actingAs($this->admin);

        $this->patchJson('/api/operation-policies/cash_session_difference', ['mode' => 'second_user', 'min_amount' => 10000])
            ->assertOk();

        $register = $this->register();

        // Bajo el umbral: cierra directo.
        $small = $this->open($register, 0)->json('data.id');
        $this->postJson("/api/cash-sessions/{$small}/close", ['counted_cash' => 5000, 'difference_reason' => 'Sobrante'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'closed');

        $sessionId = $this->open($register, 100000)->json('data.id');
        $close = fn () => $this->postJson("/api/cash-sessions/{$sessionId}/close", ['counted_cash' => 80000, 'difference_reason' => 'Faltante sin explicar']);

        $approval = $close()
            ->assertStatus(202)
            ->assertJsonPath('data.operation.value', 'cash_session_difference')
            ->assertJsonPath('data.amount', '20000.00')
            ->assertJsonPath('data.reason', 'Faltante sin explicar')
            ->assertJsonPath('data.document.cash_session_id', $sessionId)
            ->assertJsonPath('data.document.invoice_id', null)
            ->assertJsonPath('data.document.label', 'La sesión de Caja mostrador del '.now()->format('d/m/Y'))
            ->json('data');

        $this->getJson("/api/cash-sessions/{$sessionId}")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'closing')
            ->assertJsonPath('data.difference', '-20000.00')
            ->assertJsonPath('data.pending_approval.id', $approval['id']);
        $this->movement($sessionId, 'income', 1000)->assertStatus(409)->assertJsonPath('error_code', 'CASH_SESSION_NOT_OPEN');
        $close()->assertStatus(409)->assertJsonPath('error_code', 'CASH_SESSION_NOT_OPEN');
        $this->open($register)->assertStatus(409)->assertJsonPath('error_code', 'CASH_SESSION_ALREADY_OPEN');
        $this->postJson("/api/operation-approvals/{$approval['id']}/approve")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'OPERATION_APPROVAL_SELF');

        $this->assertDatabaseHas('notifications', ['notifiable_id' => $approver->id]);

        // Rechazo: vuelve a abrirse sin el conteo.
        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$approval['id']}/reject", ['notes' => 'Contar de nuevo'])->assertOk();

        $session = CashSession::find($sessionId);
        $this->assertSame(CashSessionStatus::OPEN, $session->status);
        $this->assertNull($session->counted_cash);
        $this->assertNull($session->difference);
        $this->assertNull($session->closed_by);

        // Retiro: igual.
        Sanctum::actingAs($this->admin);
        $second = $close()->assertStatus(202)->json('data.id');
        $this->postJson("/api/operation-approvals/{$second}/withdraw")->assertOk();
        $this->assertSame(CashSessionStatus::OPEN, $session->fresh()->status);

        // Aprobación: queda cerrada con el conteo pedido, a nombre de quien cerró.
        $third = $close()->assertStatus(202)->json('data.id');
        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$third}/approve")->assertOk()->assertJsonPath('data.status.value', 'approved');

        $session = $session->fresh();
        $this->assertSame(CashSessionStatus::CLOSED, $session->status);
        $this->assertSame('-20000.00', $session->difference);
        $this->assertSame($this->admin->id, $session->closed_by);
        $this->assertNull($session->open_register_id);
        $this->assertSame(3, OperationApproval::where('approvable_id', $sessionId)->count());
    }

    public function test_the_cashier_operates_only_authorized_registers(): void
    {
        $cashier = $this->user();
        $other = $this->user();
        $mine = $this->register('Caja 1', [$cashier]);
        $theirs = $this->register('Caja 2', [$other]);

        Sanctum::actingAs($other);
        $theirsSession = $this->open($theirs)->assertCreated()->json('data.id');

        Sanctum::actingAs($cashier);
        $this->open($theirs)->assertForbidden()->assertJsonPath('error_code', 'CASH_REGISTER_NOT_AUTHORIZED');
        $sessionId = $this->open($mine, 0)->assertCreated()->json('data.id');

        $this->getJson('/api/cash-sessions/current')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sessionId);
        $this->getJson('/api/cash-sessions')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/cash-sessions?cash_register_id={$mine->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/cash-sessions?user_id={$other->id}")->assertOk()->assertJsonPath('data.0.id', $theirsSession);
        $this->getJson("/api/cash-sessions/{$theirsSession}")->assertOk();

        $this->movement($theirsSession, 'income', 1000)->assertForbidden()->assertJsonPath('error_code', 'CASH_REGISTER_NOT_AUTHORIZED');
        $movement = $this->movement($sessionId, 'income', 1000)->assertCreated()->json('data');
        $this->postJson("/api/cash-movements/{$movement['id']}/cancel", ['reason' => 'Error'])->assertForbidden();
        $this->postJson("/api/cash-sessions/{$theirsSession}/close", ['counted_cash' => 100000])->assertForbidden();

        // Regla 4: quitado de la caja, deja de operarla; la sesión sigue abierta.
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/cash-registers/{$mine->id}", ['user_ids' => [$other->id]])->assertOk();
        Sanctum::actingAs($cashier);
        $this->movement($sessionId, 'income', 1000)->assertForbidden();
        $this->getJson('/api/cash-sessions/current')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame('open', CashSession::find($sessionId)->status->value);

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/cash-sessions')->assertForbidden();
            $this->getJson("/api/cash-sessions/{$sessionId}")->assertForbidden();
            $this->open($mine)->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
            $this->movement($sessionId, 'income', 1000)->assertForbidden();
            $this->getJson('/api/cash-sessions/current')->assertOk()->assertJsonCount(0, 'data');
        }
    }

    /**
     * La migración da los permisos a los roles de un taller ya creado, según la matriz; se revierte y repetirla no
     * duplica nada.
     */
    public function test_the_migration_applies_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000094_add_cash_session_permissions.php');
        $role = fn (string $name) => Role::findByName($name, 'api')->fresh()->permissions->pluck('name');
        $cashier = ['cash-sessions.index', 'cash-sessions.show', 'cash-sessions.open', 'cash-sessions.close', 'cash-movements.store'];
        $all = [...$cashier, 'cash-sessions.approve-difference', 'cash-movements.cancel'];

        $migration->down();
        $this->assertSame(0, Permission::whereIn('name', $all)->count());

        $migration->up();
        $migration->up();

        $this->assertSame(7, Permission::whereIn('name', $all)->count());
        $this->assertEqualsCanonicalizing($all, $role('administrador')->intersect($all)->values()->all());
        $this->assertEqualsCanonicalizing($cashier, $role('cajero')->intersect($all)->values()->all());

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $name) {
            $this->assertTrue($role($name)->intersect($all)->isEmpty(), $name);
        }
    }
}
