<?php

namespace Tests\Feature\Claims;

use App\Enums\ClaimStatus;
use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\Claim;
use App\Models\ClaimDocument;
use App\Models\ClaimStageEvent;
use App\Models\Reception;
use App\Models\User;
use App\Services\ClaimStatusService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * SIN-02: etapas del siniestro (docs/diseno-sin-02.md, reglas 1 a 13). Ninguna etapa cambia `claims.status`.
 */
class ClaimStageTest extends ClaimTestCase
{
    private function claimOn(Reception $reception, array $overrides = []): Claim
    {
        return Claim::findOrFail($this->postJson('/api/claims', $this->claimBody($reception->id, $this->insurer(), $overrides))->assertCreated()->json('data.id'));
    }

    private function userWithRole(string $role): User
    {
        $user = User::create([
            'name' => $role.'_'.Str::random(6),
            'first_name' => 'Test',
            'last_name' => ucfirst($role),
            'email' => Str::random(10).'@test.local',
            'password' => bcrypt('password'),
        ]);

        return $role === '' ? $user : $user->assignRole($role);
    }

    private function stage(Claim $claim, array $data): TestResponse
    {
        return $this->postJson("/api/claims/{$claim->id}/stages", $data);
    }

    private function document(Claim $claim): ClaimDocument
    {
        return ClaimDocument::create([
            'claim_id' => $claim->id,
            'type' => 'adjuster_report',
            'original_name' => 'informe.pdf',
            'path' => 'claims/informe-'.self::uniqueDigits(6).'.pdf',
            'mime' => 'application/pdf',
            'size' => 1024,
            'sha256' => str_repeat('a', 64),
            'uploaded_by' => User::firstOrFail()->id,
        ]);
    }

    private function budget(Reception $reception, string $responsibility, bool $approve): int
    {
        $budgetId = $this->postJson('/api/budgets', ['reception_id' => $reception->id])->assertCreated()->json('data.id');
        $this->postJson("/api/budgets/{$budgetId}/items", [
            'type' => 'labor', 'description' => 'Chapería', 'quantity' => 1, 'unit_price' => 500000, 'responsibility' => $responsibility,
        ])->assertCreated();
        $this->postJson("/api/budgets/{$budgetId}/send")->assertOk();
        if ($approve) {
            $this->postJson("/api/budgets/{$budgetId}/approve")->assertOk();
        }

        return $budgetId;
    }

    private function suggested(Claim $claim): ?string
    {
        return $this->getJson("/api/claims/{$claim->id}/stages")->assertOk()->json('data.suggested_stage.value');
    }

    public function test_a_new_stage_closes_the_open_one_without_changing_the_claim_status(): void
    {
        $admin = $this->actingAsAdmin();
        $claim = $this->claimOn($this->openReception());
        $document = $this->document($claim);

        $first = $this->stage($claim, ['stage' => 'inspection', 'waiting_on' => 'adjuster', 'next_follow_up_date' => now()->addDays(2)->toDateString(), 'document_ids' => [$document->id]])
            ->assertCreated()
            ->assertJsonPath('data.stage.value', 'inspection')
            ->assertJsonPath('data.stage.label', 'Inspección del perito')
            ->assertJsonPath('data.is_open', true)
            ->assertJsonPath('data.assigned_to.id', $admin->id)
            ->assertJsonPath('data.waiting_on.label', 'Perito')
            ->assertJsonPath('data.documents.0.id', $document->id)
            ->json('data');

        $this->stage($claim, ['stage' => 'quote'])->assertCreated()->assertJsonPath('data.is_open', true);

        $closed = ClaimStageEvent::findOrFail($first['id']);
        $this->assertNotNull($closed->ended_at);
        $this->assertSame('next_stage', $closed->end_reason->value);
        $this->assertSame(1, ClaimStageEvent::where('claim_id', $claim->id)->whereNull('ended_at')->count());
        $this->assertSame(ClaimStatus::OPEN, $claim->refresh()->status);

        $this->getJson("/api/claims/{$claim->id}/stages")->assertOk()
            ->assertJsonPath('data.current.stage.value', 'quote')
            ->assertJsonCount(2, 'data.events')
            ->assertJsonPath('data.events.1.end_reason.value', 'next_stage');

        // El listado y el detalle del siniestro traen la etapa abierta.
        $this->getJson("/api/claims/{$claim->id}")->assertOk()->assertJsonPath('data.current_stage.stage.value', 'quote');
        $this->getJson('/api/claims')->assertOk()->assertJsonPath('data.0.current_stage.stage.value', 'quote');

        $this->assertTrue(AuditLog::where('auditable_id', $first['id'])->where('event', 'created')->exists());
    }

    public function test_stage_data_is_validated(): void
    {
        $this->actingAsAdmin();
        $claim = $this->claimOn($this->openReception());
        $other = $this->claimOn($this->openReception());
        $deleted = $this->document($claim);
        $deleted->delete();

        $this->stage($claim, ['stage' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('stage');
        $this->stage($claim, ['stage' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('notes');
        $this->stage($claim, ['stage' => 'quote', 'started_at' => now()->addHour()->toDateTimeString()])->assertUnprocessable()->assertJsonValidationErrors('started_at');
        $this->stage($claim, ['stage' => 'quote', 'started_at' => now()->subYear()->toDateTimeString()])->assertUnprocessable()->assertJsonValidationErrors('started_at');
        $this->stage($claim, ['stage' => 'quote', 'next_follow_up_date' => now()->subDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('next_follow_up_date');
        $this->stage($claim, ['stage' => 'quote', 'document_ids' => [$this->document($other)->id]])->assertUnprocessable()->assertJsonValidationErrors('document_ids');
        $this->stage($claim, ['stage' => 'quote', 'document_ids' => [$deleted->id]])->assertUnprocessable()->assertJsonValidationErrors('document_ids');

        $cashier = $this->userWithRole('cajero');
        $this->stage($claim, ['stage' => 'quote', 'assigned_to' => $cashier->id])->assertUnprocessable()->assertJsonValidationErrors('assigned_to');

        // El inicio no puede ser anterior al de la etapa abierta (fechas explícitas: sin depender de cuánto tarda el test).
        Claim::whereKey($claim->id)->update(['created_at' => now()->subHours(2)]);
        $this->stage($claim, ['stage' => 'inspection', 'started_at' => now()->subHour()->toDateTimeString()])->assertCreated();
        $this->stage($claim, ['stage' => 'quote', 'started_at' => now()->subMinutes(90)->toDateTimeString()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('started_at')
            ->assertJsonPath('errors.started_at.0', fn (string $message) => str_starts_with($message, 'El inicio no puede ser anterior al de la etapa abierta'));
        $this->stage($claim, ['stage' => 'other', 'notes' => 'El dueño viaja'])->assertCreated();
    }

    public function test_only_the_open_stage_is_edited_and_only_its_editable_fields(): void
    {
        $this->actingAsAdmin();
        $claim = $this->claimOn($this->openReception());
        $chief = $this->userWithRole('jefe-taller');
        $first = $this->stage($claim, ['stage' => 'inspection'])->assertCreated()->json('data.id');

        $this->patchJson("/api/claims/{$claim->id}/stages/{$first}", ['stage' => 'repair'])->assertUnprocessable()->assertJsonValidationErrors('stage');
        $this->patchJson("/api/claims/{$claim->id}/stages/{$first}", ['started_at' => now()->toDateTimeString()])->assertUnprocessable()->assertJsonValidationErrors('started_at');

        $this->patchJson("/api/claims/{$claim->id}/stages/{$first}", [
            'assigned_to' => $chief->id, 'waiting_on' => 'insurer', 'next_follow_up_date' => now()->toDateString(), 'notes' => 'Llamar al perito',
        ])->assertOk()
            ->assertJsonPath('data.assigned_to.id', $chief->id)
            ->assertJsonPath('data.waiting_on.value', 'insurer')
            ->assertJsonPath('data.notes', 'Llamar al perito')
            ->assertJsonPath('data.follow_up_overdue', false);

        $this->stage($claim, ['stage' => 'quote'])->assertCreated();
        $this->patchJson("/api/claims/{$claim->id}/stages/{$first}", ['notes' => 'Tarde'])->assertUnprocessable()->assertJsonPath('error_code', 'CLAIM_STAGE_CLOSED');

        // Una etapa de otro siniestro no se edita por esta ruta.
        $other = $this->claimOn($this->openReception());
        $this->patchJson("/api/claims/{$other->id}/stages/{$first}", ['notes' => 'x'])->assertNotFound();
    }

    public function test_the_open_stage_is_closed_by_hand(): void
    {
        $admin = $this->actingAsAdmin();
        $claim = $this->claimOn($this->openReception());
        $id = $this->stage($claim, ['stage' => 'parts'])->assertCreated()->json('data.id');

        $this->postJson("/api/claims/{$claim->id}/stages/{$id}/close")->assertOk()
            ->assertJsonPath('data.is_open', false)
            ->assertJsonPath('data.end_reason.value', 'manual')
            ->assertJsonPath('data.ended_by.id', $admin->id);

        $this->postJson("/api/claims/{$claim->id}/stages/{$id}/close")->assertUnprocessable()->assertJsonPath('error_code', 'CLAIM_STAGE_CLOSED');
        $this->getJson("/api/claims/{$claim->id}/stages")->assertOk()->assertJsonPath('data.current', null);
        $this->assertSame(ClaimStatus::OPEN, $claim->refresh()->status);
    }

    public function test_stages_close_with_the_claim_and_reopen_when_the_delivery_is_cancelled(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $claim = $this->claimOn($reception);
        $id = $this->stage($claim, ['stage' => 'billing'])->assertCreated()->json('data.id');
        $statuses = app(ClaimStatusService::class);

        $statuses->receptionDelivered($reception);
        $event = ClaimStageEvent::findOrFail($id);
        $this->assertSame('claim_closed', $event->end_reason->value);
        $this->assertNull($event->ended_by);

        $this->stage($claim, ['stage' => 'repair'])->assertUnprocessable()->assertJsonPath('error_code', 'CLAIM_STAGE_CLAIM_NOT_OPEN');
        $this->postJson("/api/claims/{$claim->id}/stages/{$id}/close")->assertUnprocessable()->assertJsonPath('error_code', 'CLAIM_STAGE_CLAIM_NOT_OPEN');

        // P-4: al anular la entrega vuelve la etapa que se cerró con ella.
        $statuses->deliveryCancelled($reception);
        $this->assertTrue(ClaimStageEvent::findOrFail($id)->isOpen());
        $this->assertSame(ClaimStatus::OPEN, $claim->refresh()->status);

        // Cancelar el siniestro a mano la cierra.
        $this->postJson("/api/claims/{$claim->id}/cancel", ['reason' => 'El cliente desistió'])->assertOk();
        $this->assertSame('claim_cancelled', ClaimStageEvent::findOrFail($id)->end_reason->value);

        // Cancelar la recepción también.
        $reception2 = $this->openReception();
        $claim2 = $this->claimOn($reception2);
        $id2 = $this->stage($claim2, ['stage' => 'inspection'])->assertCreated()->json('data.id');
        $statuses->receptionCancelled($reception2, 'Sin repuestos', User::firstOrFail()->id);
        $this->assertSame('claim_cancelled', ClaimStageEvent::findOrFail($id2)->end_reason->value);
        $this->assertSame(ClaimStatus::CANCELLED, $claim2->refresh()->status);
    }

    public function test_a_manually_closed_stage_is_not_reopened_with_the_claim(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $claim = $this->claimOn($reception);
        $id = $this->stage($claim, ['stage' => 'billing'])->assertCreated()->json('data.id');
        $this->postJson("/api/claims/{$claim->id}/stages/{$id}/close")->assertOk();

        $statuses = app(ClaimStatusService::class);
        $statuses->receptionDelivered($reception);
        $statuses->deliveryCancelled($reception);

        $this->assertFalse(ClaimStageEvent::findOrFail($id)->isOpen());
        $this->assertSame('manual', ClaimStageEvent::findOrFail($id)->end_reason->value);
    }

    public function test_the_suggested_stage_follows_the_claim_data(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $claim = $this->claimOn($reception, ['inspected_at' => null]);

        $this->assertSame('inspection', $this->suggested($claim));
        $claim->update(['inspected_at' => now()]);
        $this->assertSame('quote', $this->suggested($claim));

        // Enviado con ítems de la aseguradora y sin autorización.
        $budgetId = $this->budget($reception, 'insurer', false);
        $this->assertSame('insurer_authorization', $this->suggested($claim));

        $this->getJson("/api/claims/{$claim->id}/stages")->assertOk()->assertJsonPath('data.stage_mismatch', true);
        $this->stage($claim, ['stage' => 'insurer_authorization'])->assertCreated();
        $this->getJson("/api/claims/{$claim->id}/stages")->assertOk()->assertJsonPath('data.stage_mismatch', false);

        $items = Budget::with('items')->findOrFail($budgetId)->items
            ->map(fn ($item) => ['budget_item_id' => $item->id, 'decision' => 'authorized'])->all();
        $this->postJson("/api/budgets/{$budgetId}/insurer-authorizations", [
            'amounts_include_tax' => false, 'decided_at' => now()->toDateString(), 'channel' => 'email', 'items' => $items,
        ])->assertCreated();
        $this->assertSame('owner_acceptance', $this->suggested($claim));

        $this->postJson("/api/budgets/{$budgetId}/approve")->assertOk();
        $this->assertSame('repair', $this->suggested($claim));

        // Un complementario enviado sin autorizar durante la reparación vuelve a pedir la autorización.
        $supplement = $this->postJson('/api/budgets', ['reception_id' => $reception->id, 'parent_budget_id' => $budgetId])->assertCreated()->json('data.id');
        $this->postJson("/api/budgets/{$supplement}/items", ['type' => 'labor', 'description' => 'Larguero', 'quantity' => 1, 'unit_price' => 300000, 'responsibility' => 'insurer'])->assertCreated();
        $this->postJson("/api/budgets/{$supplement}/send")->assertOk();
        $this->assertSame('insurer_authorization', $this->suggested($claim));
    }

    public function test_completed_work_orders_suggest_billing(): void
    {
        $this->actingAsAdmin();
        [, , $claim] = $this->completedClaimWorkOrder();

        $this->assertSame('billing', $this->suggested($claim));

        $claim->update(['status' => ClaimStatus::CLOSED]);
        $this->getJson("/api/claims/{$claim->id}/stages")->assertOk()
            ->assertJsonPath('data.suggested_stage', null)
            ->assertJsonPath('data.stage_mismatch', false);
    }

    public function test_the_board_groups_open_claims_and_marks_overdue_follow_ups(): void
    {
        $this->actingAsAdmin();
        $chief = $this->userWithRole('jefe-taller');
        $withoutStage = $this->claimOn($this->openReception());
        $overdue = $this->claimOn($this->openReception());
        $mine = $this->claimOn($this->openReception());
        $closed = $this->claimOn($this->openReception());

        $overdueId = $this->stage($overdue, ['stage' => 'inspection', 'assigned_to' => $chief->id])->assertCreated()->json('data.id');
        ClaimStageEvent::whereKey($overdueId)->update(['next_follow_up_date' => now()->subDays(2)->toDateString()]);
        $this->stage($mine, ['stage' => 'inspection', 'next_follow_up_date' => now()->addDay()->toDateString()])->assertCreated();
        $closed->update(['status' => ClaimStatus::CLOSED]);

        $rows = $this->getJson('/api/claim-stages/board')->assertOk()->json('data');
        $this->assertSame([$withoutStage->id, $overdue->id, $mine->id], array_column(array_column($rows, 'claim'), 'id'));
        $this->assertNull($rows[0]['current']);
        $this->assertSame('inspection', $rows[0]['suggested_stage']['value']);
        $this->assertTrue($rows[1]['follow_up_overdue']);
        $this->assertTrue($rows[1]['current']['follow_up_overdue']);
        $this->assertFalse($rows[2]['follow_up_overdue']);

        $this->assertSame([$overdue->id], array_column(array_column($this->getJson("/api/claim-stages/board?assigned_to={$chief->id}")->json('data'), 'claim'), 'id'));
        $this->assertSame([$overdue->id], array_column(array_column($this->getJson('/api/claim-stages/board?overdue=1')->json('data'), 'claim'), 'id'));
        $this->assertSame([$mine->id], array_column(array_column($this->getJson("/api/claim-stages/board?insurer_id={$mine->insurer_id}")->json('data'), 'claim'), 'id'));
    }

    public function test_permissions_by_role(): void
    {
        $this->actingAsAdmin();
        $claim = $this->claimOn($this->openReception());
        $id = $this->stage($claim, ['stage' => 'inspection'])->assertCreated()->json('data.id');

        foreach (['recepcionista', 'jefe-taller'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/claim-stages/board')->assertOk();
            $this->getJson('/api/claim-stages/assignees')->assertOk();
            $this->patchJson("/api/claims/{$claim->id}/stages/{$id}", ['notes' => $role])->assertOk();
            $id = $this->stage($claim, ['stage' => 'quote'])->assertCreated()->json('data.id');
        }

        $this->actingAsRole('cajero');
        $this->getJson("/api/claims/{$claim->id}/stages")->assertOk();
        $this->getJson('/api/claim-stages/board')->assertOk();
        $this->getJson("/api/claims/{$claim->id}")->assertOk()->assertJsonPath('data.current_stage.stage.value', 'quote');
        $this->stage($claim, ['stage' => 'repair'])->assertForbidden();
        $this->patchJson("/api/claims/{$claim->id}/stages/{$id}", ['notes' => 'x'])->assertForbidden();
        $this->postJson("/api/claims/{$claim->id}/stages/{$id}/close")->assertForbidden();
        $this->getJson('/api/claim-stages/assignees')->assertForbidden();

        foreach (['mechanic', 'deposito'] as $role) {
            $this->actingAsRole($role);
            $this->getJson("/api/claims/{$claim->id}/stages")->assertForbidden();
            $this->getJson('/api/claim-stages/board')->assertForbidden();
        }

        // Sin el permiso de etapas, el siniestro no trae la etapa.
        $user = $this->userWithRole('');
        $user->givePermissionTo('claims.show');
        Sanctum::actingAs($user);
        $this->getJson("/api/claims/{$claim->id}")->assertOk()->assertJsonMissingPath('data.current_stage');
    }
}
