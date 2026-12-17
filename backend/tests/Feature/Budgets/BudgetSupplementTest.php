<?php

namespace Tests\Feature\Budgets;

use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\Diagnostic;
use App\Models\DiagnosticItem;
use App\Models\DiagnosticItemTemplate;
use App\Models\Reception;
use App\Models\User;
use App\Services\BudgetService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Claims\ClaimTestCase;

/**
 * Presupuestos complementarios (SIN-01, docs/diseno-sin-01.md): tipo y padre, daño del diagnóstico y envío a la
 * aseguradora.
 */
class BudgetSupplementTest extends ClaimTestCase
{
    private function draft(Reception $reception, array $data = []): int
    {
        return $this->postJson('/api/budgets', ['reception_id' => $reception->id, ...$data])->assertCreated()->json('data.id');
    }

    private function addLine(int $budgetId, string $responsibility = 'owner'): void
    {
        $this->postJson("/api/budgets/{$budgetId}/items", [
            'type' => 'labor', 'description' => 'Chapería de puerta', 'quantity' => 1, 'unit_price' => 500000, 'responsibility' => $responsibility,
        ])->assertCreated();
    }

    private function approved(Reception $reception, string $responsibility = 'owner'): int
    {
        $budgetId = $this->draft($reception);
        $this->addLine($budgetId, $responsibility);
        $this->postJson("/api/budgets/{$budgetId}/send")->assertOk();
        $this->postJson("/api/budgets/{$budgetId}/approve")->assertOk();

        return $budgetId;
    }

    private function sentWithInsurerLine(Reception $reception): int
    {
        $budgetId = $this->draft($reception);
        $this->addLine($budgetId, 'insurer');
        $this->postJson("/api/budgets/{$budgetId}/send")->assertOk();

        return $budgetId;
    }

    private function claimOn(Reception $reception): int
    {
        return $this->postJson('/api/claims', $this->claimBody($reception->id, $this->insurer()))->assertCreated()->json('data.id');
    }

    private function diagnosticItem(Reception $reception, string $status = 'completed'): DiagnosticItem
    {
        $diagnostic = Diagnostic::create(['reception_id' => $reception->id, 'status' => $status]);

        $template = DiagnosticItemTemplate::create(['code' => 'DIA-'.self::uniqueDigits(6), 'title' => 'Daño oculto en el larguero', 'severity' => 'high']);

        return DiagnosticItem::create([
            'diagnostic_id' => $diagnostic->id,
            'diagnostic_item_template_id' => $template->id,
            'title' => $template->title,
        ]);
    }

    private function authorize(int $budgetId, string $decidedAt): void
    {
        $items = Budget::with('items')->findOrFail($budgetId)->items->where('responsibility.value', 'insurer')->values()
            ->map(fn ($item) => ['budget_item_id' => $item->id, 'decision' => 'authorized'])->all();

        $this->postJson("/api/budgets/{$budgetId}/insurer-authorizations", [
            'amounts_include_tax' => false,
            'decided_at' => $decidedAt,
            'channel' => 'email',
            'items' => $items,
        ])->assertCreated();
    }

    public function test_a_supplement_hangs_from_an_approved_initial_budget(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $initialId = $this->approved($reception);

        $supplement = $this->postJson('/api/budgets', ['reception_id' => $reception->id, 'parent_budget_id' => $initialId])
            ->assertCreated()
            ->assertJsonPath('data.kind.value', 'supplement')
            ->assertJsonPath('data.kind.label', 'Complementario')
            ->assertJsonPath('data.parent_budget_id', $initialId)
            ->assertJsonPath('data.parent.id', $initialId)
            ->json('data');

        $this->getJson("/api/budgets/{$initialId}")
            ->assertOk()
            ->assertJsonPath('data.kind.value', 'initial')
            ->assertJsonPath('data.parent', null)
            ->assertJsonPath('data.insurer_sent_at', null)
            ->assertJsonCount(1, 'data.supplements')
            ->assertJsonPath('data.supplements.0.code', $supplement['code']);

        $this->getJson("/api/budgets?reception_id={$reception->id}&kind=supplement")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.parent.code', Budget::findOrFail($initialId)->code);

        // El complementario sigue su propio flujo y genera su propio PDF.
        $this->addLine($supplement['id']);
        $this->postJson("/api/budgets/{$supplement['id']}/send")->assertOk();
        $this->get("/api/budgets/{$supplement['id']}/pdf")->assertOk();
    }

    public function test_budgets_created_without_parent_are_initial(): void
    {
        $this->actingAsAdmin();
        $budget = app(BudgetService::class)->create(['reception_id' => $this->openReception()->id], User::firstOrFail()->id);

        $this->assertSame('initial', $budget->refresh()->kind->value);
        $this->assertNull($budget->parent_budget_id);
    }

    public function test_the_parent_must_be_an_approved_initial_budget_of_the_same_reception(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $draftId = $this->draft($reception);
        $otherId = $this->approved($this->openReception());
        $initialId = $this->approved($reception);
        $supplementId = $this->draft($reception, ['parent_budget_id' => $initialId]);

        foreach ([$draftId, $otherId, $supplementId] as $parentId) {
            $this->postJson('/api/budgets', ['reception_id' => $reception->id, 'parent_budget_id' => $parentId])
                ->assertStatus(422)
                ->assertJsonPath('error_code', 'BUDGET_PARENT_INVALID');
        }

        $this->patchJson("/api/budgets/{$draftId}", ['parent_budget_id' => $draftId])
            ->assertStatus(422)->assertJsonPath('error_code', 'BUDGET_PARENT_INVALID');
        $this->postJson('/api/budgets', ['reception_id' => $reception->id, 'parent_budget_id' => 999999])
            ->assertStatus(422)->assertJsonValidationErrors('parent_budget_id');

        $this->assertSame(4, Budget::count());
    }

    public function test_the_parent_and_diagnostic_items_change_only_in_draft(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $initialId = $this->approved($reception);
        $item = $this->diagnosticItem($reception);
        $budgetId = $this->draft($reception);

        $this->patchJson("/api/budgets/{$budgetId}", ['parent_budget_id' => $initialId, 'diagnostic_item_ids' => [$item->id]])
            ->assertOk()
            ->assertJsonPath('data.kind.value', 'supplement')
            ->assertJsonPath('data.diagnostic_items.0.id', $item->id);

        $this->patchJson("/api/budgets/{$budgetId}", ['parent_budget_id' => null, 'diagnostic_item_ids' => []])
            ->assertOk()
            ->assertJsonPath('data.kind.value', 'initial')
            ->assertJsonPath('data.parent_budget_id', null)
            ->assertJsonCount(0, 'data.diagnostic_items');

        $this->addLine($budgetId);
        $this->postJson("/api/budgets/{$budgetId}/send")->assertOk();

        $this->patchJson("/api/budgets/{$budgetId}", ['parent_budget_id' => $initialId])
            ->assertStatus(422)->assertJsonPath('error_code', 'BUDGET_NOT_EDITABLE');
        $this->patchJson("/api/budgets/{$budgetId}", ['diagnostic_item_ids' => [$item->id]])
            ->assertStatus(422)->assertJsonPath('error_code', 'BUDGET_NOT_EDITABLE');
        $this->assertSame(0, DB::table('budget_diagnostic_item')->count());
    }

    public function test_diagnostic_items_belong_to_non_cancelled_diagnostics_of_the_reception(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $item = $this->diagnosticItem($reception);
        $other = $this->diagnosticItem($reception);
        $foreign = $this->diagnosticItem($this->openReception());
        $cancelled = $this->diagnosticItem($reception, 'cancelled');

        foreach ([$foreign, $cancelled] as $invalid) {
            $this->postJson('/api/budgets', ['reception_id' => $reception->id, 'diagnostic_item_ids' => [$item->id, $invalid->id]])
                ->assertStatus(422)->assertJsonValidationErrors('diagnostic_item_ids');
        }
        $this->assertSame(0, Budget::count());

        $budgetId = $this->postJson('/api/budgets', ['reception_id' => $reception->id, 'diagnostic_item_ids' => [$item->id, $other->id]])
            ->assertCreated()
            ->assertJsonCount(2, 'data.diagnostic_items')
            ->assertJsonPath('data.diagnostic_items.0.title', 'Daño oculto en el larguero')
            ->assertJsonPath('data.diagnostic_items.0.photos_count', 0)
            ->json('data.id');

        // Si el ítem del diagnóstico se elimina, el vínculo desaparece y el presupuesto no cambia.
        $other->delete();
        $this->getJson("/api/budgets/{$budgetId}")->assertOk()->assertJsonCount(1, 'data.diagnostic_items');
    }

    public function test_insurer_send_requires_an_open_claim_insurer_lines_and_a_sent_budget(): void
    {
        $this->actingAsAdmin();
        $body = ['sent_at' => now()->toDateString(), 'channel' => 'email'];

        $withoutClaim = $this->openReception();
        $ownerOnly = $this->draft($withoutClaim);
        $this->addLine($ownerOnly);
        $this->postJson("/api/budgets/{$ownerOnly}/send")->assertOk();
        $this->putJson("/api/budgets/{$ownerOnly}/insurer-sent", $body)
            ->assertStatus(422)->assertJsonPath('error_code', 'BUDGET_INSURER_SEND_NOT_ALLOWED');

        $reception = $this->openReception();
        $this->claimOn($reception);
        $draftId = $this->draft($reception);
        $this->addLine($draftId, 'insurer');
        $this->putJson("/api/budgets/{$draftId}/insurer-sent", $body)
            ->assertStatus(422)->assertJsonPath('error_code', 'BUDGET_INSURER_SEND_NOT_ALLOWED');

        $ownerLines = $this->draft($reception);
        $this->addLine($ownerLines);
        $this->postJson("/api/budgets/{$ownerLines}/send")->assertOk();
        $this->putJson("/api/budgets/{$ownerLines}/insurer-sent", $body)
            ->assertStatus(422)->assertJsonPath('error_code', 'BUDGET_INSURER_SEND_NOT_ALLOWED');

        $budgetId = $this->sentWithInsurerLine($reception);
        $this->putJson("/api/budgets/{$budgetId}/insurer-sent", ['sent_at' => now()->addDay()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors('sent_at');
        $this->putJson("/api/budgets/{$budgetId}/insurer-sent", ['sent_at' => now()->subDay()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors('sent_at');
        $this->putJson("/api/budgets/{$budgetId}/insurer-sent", ['sent_at' => now()->toDateString(), 'channel' => 'paloma'])
            ->assertStatus(422)->assertJsonValidationErrors('channel');

        $this->putJson("/api/budgets/{$budgetId}/insurer-sent", $body)
            ->assertOk()
            ->assertJsonPath('data.insurer_sent_at', now()->toDateString())
            ->assertJsonPath('data.insurer_sent_channel.value', 'email')
            ->assertJsonPath('data.insurer_sent_by.id', auth()->id());

        // Se audita como un cambio del presupuesto.
        $this->assertTrue(AuditLog::where(['auditable_type' => 'budget', 'auditable_id' => $budgetId, 'event' => 'updated'])->get()
            ->contains(fn (AuditLog $log) => array_key_exists('insurer_sent_at', (array) $log->new_values)));
    }

    public function test_insurer_send_is_corrected_until_the_first_authorization(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $this->claimOn($reception);

        $budgetId = $this->sentWithInsurerLine($reception);
        $this->putJson("/api/budgets/{$budgetId}/insurer-sent", ['sent_at' => now()->toDateString(), 'channel' => 'email'])->assertOk();
        $this->putJson("/api/budgets/{$budgetId}/insurer-sent", ['sent_at' => now()->toDateString()])
            ->assertOk()->assertJsonPath('data.insurer_sent_channel', null);

        $this->authorize($budgetId, now()->toDateString());
        $this->putJson("/api/budgets/{$budgetId}/insurer-sent", ['sent_at' => now()->toDateString()])
            ->assertStatus(422)->assertJsonPath('error_code', 'BUDGET_INSURER_SEND_NOT_ALLOWED');

        // Sin fecha de envío, se puede registrar después de la autorización, pero no con una fecha posterior a ella.
        $late = $this->sentWithInsurerLine($reception);
        Budget::whereKey($late)->update(['created_at' => now()->subDays(5)]);
        $this->authorize($late, now()->subDays(2)->toDateString());
        $this->putJson("/api/budgets/{$late}/insurer-sent", ['sent_at' => now()->subDay()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors('sent_at');
        $this->putJson("/api/budgets/{$late}/insurer-sent", ['sent_at' => now()->subDays(3)->toDateString()])
            ->assertOk()->assertJsonPath('data.insurer_sent_at', now()->subDays(3)->toDateString());
    }

    public function test_the_claim_summary_shows_kind_parent_and_insurer_send(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $claimId = $this->claimOn($reception);
        $initialId = $this->approved($reception, 'insurer');
        $supplementId = $this->draft($reception, ['parent_budget_id' => $initialId]);
        $this->addLine($supplementId, 'insurer');
        $this->postJson("/api/budgets/{$supplementId}/send")->assertOk();
        $this->putJson("/api/budgets/{$supplementId}/insurer-sent", ['sent_at' => now()->toDateString()])->assertOk();

        $rows = collect($this->getJson("/api/claims/{$claimId}/summary")->assertOk()->json('data.budgets.items'))->keyBy('budget_id');

        $this->assertSame('initial', $rows[$initialId]['kind']);
        $this->assertNull($rows[$initialId]['parent_code']);
        $this->assertNull($rows[$initialId]['insurer_sent_at']);
        $this->assertSame('supplement', $rows[$supplementId]['kind']);
        $this->assertSame($initialId, $rows[$supplementId]['parent_budget_id']);
        $this->assertSame(Budget::findOrFail($initialId)->code, $rows[$supplementId]['parent_code']);
        $this->assertSame(now()->toDateString(), $rows[$supplementId]['insurer_sent_at']);
    }

    public function test_insurer_send_permissions_by_role(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $this->claimOn($reception);
        $budgetId = $this->sentWithInsurerLine($reception);
        $body = ['sent_at' => now()->toDateString()];

        $this->actingAsRole('cajero');
        $this->putJson("/api/budgets/{$budgetId}/insurer-sent", $body)->assertForbidden();
        $this->actingAsRole('mechanic');
        $this->putJson("/api/budgets/{$budgetId}/insurer-sent", $body)->assertForbidden();

        $this->actingAsRole('jefe-taller');
        $this->putJson("/api/budgets/{$budgetId}/insurer-sent", $body)->assertOk();
        $this->actingAsRole('recepcionista');
        $this->putJson("/api/budgets/{$budgetId}/insurer-sent", $body)->assertOk();
    }
}
