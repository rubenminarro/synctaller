<?php

namespace Tests\Feature\Claims;

use App\Models\Claim;
use App\Models\InsurerAuthorization;
use App\Models\Reception;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * SIN-03: vigencia de la autorización y motivo de rechazo por línea (docs/diseno-sin-03.md, reglas 1 a 11). Nada de esto
 * bloquea una operación.
 */
class InsurerAuthorizationValidityTest extends ClaimTestCase
{
    private function claimOn(Reception $reception): Claim
    {
        return Claim::findOrFail($this->postJson('/api/claims', $this->claimBody($reception->id, $this->insurer()))->assertCreated()->json('data.id'));
    }

    /** Presupuesto enviado con dos líneas a cargo de la aseguradora. */
    private function sentBudget(Reception $reception): int
    {
        $budgetId = $this->postJson('/api/budgets', ['reception_id' => $reception->id])->assertCreated()->json('data.id');
        foreach (['Chapería' => 500000, 'Pintura' => 300000] as $description => $price) {
            $this->postJson("/api/budgets/{$budgetId}/items", [
                'type' => 'labor', 'description' => $description, 'quantity' => 1, 'unit_price' => $price, 'responsibility' => 'insurer',
            ])->assertCreated();
        }
        $this->postJson("/api/budgets/{$budgetId}/send")->assertOk();

        return $budgetId;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines  decisiones por línea, en orden (por defecto, autorizada)
     */
    private function register(int $budgetId, array $lines = [], array $overrides = []): TestResponse
    {
        $items = $this->getJson("/api/budgets/{$budgetId}")->json('data.items');

        return $this->postJson("/api/budgets/{$budgetId}/insurer-authorizations", [
            'amounts_include_tax' => false,
            'decided_at' => now()->toDateString(),
            'channel' => 'email',
            'items' => collect($items)->values()->map(fn ($item, $i) => ['budget_item_id' => $item['id'], 'decision' => 'authorized', ...($lines[$i] ?? [])])->all(),
            ...$overrides,
        ]);
    }

    public function test_the_validity_is_stored_and_its_markers_are_calculated_by_the_api(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $this->claimOn($reception);
        $budgetId = $this->sentBudget($reception);

        $this->register($budgetId, [], ['decided_at' => now()->subDays(3)->toDateString(), 'valid_until' => now()->subDays(4)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('valid_until');
        $this->register($budgetId, [], ['valid_until' => '17-12-2026'])->assertUnprocessable()->assertJsonValidationErrors('valid_until');

        $data = $this->register($budgetId, [], ['valid_until' => now()->addDays(5)->toDateString()])->assertCreated()->json('data');
        $this->assertSame(now()->addDays(5)->toDateString(), $data['valid_until']);
        $this->assertFalse($data['is_expired']);
        $this->assertTrue($data['expires_soon']);
        $this->assertSame(5, $data['days_to_expiry']);

        $far = $this->register($budgetId, [], ['valid_until' => now()->addDays(30)->toDateString()])->assertCreated()->json('data');
        $this->assertFalse($far['expires_soon']);
        $this->assertSame(30, $far['days_to_expiry']);

        // Sin vigencia: "sin dato", nunca vencida.
        $none = $this->register($budgetId)->assertCreated()->json('data');
        $this->assertNull($none['valid_until']);
        $this->assertFalse($none['is_expired']);
        $this->assertNull($none['days_to_expiry']);

        // Una versión nueva que solo cambia la vigencia no pide evidencia (regla 3) y la anterior deja de marcarse.
        $expired = $this->register($budgetId, [], ['decided_at' => now()->subDays(10)->toDateString(), 'valid_until' => now()->subDay()->toDateString()])
            ->assertCreated()->json('data');
        $this->assertTrue($expired['is_expired']);
        $this->assertSame(-1, $expired['days_to_expiry']);
        $versions = $this->getJson("/api/budgets/{$budgetId}/insurer-authorizations")->assertOk()->json('data');
        $this->assertSame([false, false, false, true], array_column($versions, 'is_expired'));

        $this->getJson("/api/budgets/{$budgetId}")->assertOk()
            ->assertJsonPath('data.insurer_authorization.valid_until', now()->subDay()->toDateString())
            ->assertJsonPath('data.insurer_authorization.is_expired', true);
    }

    public function test_an_expired_authorization_is_only_flagged_and_stops_mattering_once_the_work_order_starts(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $claim = $this->claimOn($reception);
        $budgetId = $this->sentBudget($reception);
        $authorizationId = $this->register($budgetId, [], ['decided_at' => now()->subDays(20)->toDateString(), 'valid_until' => now()->subDays(2)->toDateString()])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/budgets/{$budgetId}/approve")->assertOk();

        $code = $this->getJson("/api/budgets/{$budgetId}")->json('data.code');
        $alerts = $this->getJson("/api/claims/{$claim->id}/summary")->assertOk()->json('data.alerts');
        $this->assertContains("La autorización del presupuesto {$code} venció el ".now()->subDays(2)->format('d/m/Y').': confirme con la aseguradora antes de empezar.', $alerts);
        $board = collect($this->getJson('/api/claim-stages/board')->assertOk()->json('data'))->firstWhere('claim.id', $claim->id);
        $this->assertTrue($board['authorization_expired']);

        // Nunca bloquea (P-1): la OT se crea y, pendiente, la marca sigue.
        $workOrder = $this->createWorkOrder($budgetId);
        $this->assertTrue($this->getJson("/api/budgets/{$budgetId}/insurer-authorizations/{$authorizationId}")->json('data.is_expired'));

        // Con la OT en curso la vigencia ya no importa (P-4).
        $this->startWorkOrder($workOrder)->assertOk();
        $data = $this->getJson("/api/budgets/{$budgetId}/insurer-authorizations/{$authorizationId}")->assertOk()->json('data');
        $this->assertFalse($data['is_expired']);
        $this->assertNull($data['days_to_expiry']);
        $this->assertSame(now()->subDays(2)->toDateString(), $data['valid_until']);
        $this->assertEmpty(array_filter($this->getJson("/api/claims/{$claim->id}/summary")->json('data.alerts'), fn ($a) => str_contains($a, 'venció')));
        $this->assertFalse(collect($this->getJson('/api/claim-stages/board')->json('data'))->firstWhere('claim.id', $claim->id)['authorization_expired']);
    }

    public function test_partial_and_not_covered_lines_require_a_reason(): void
    {
        $this->actingAsAdmin();
        $reception = $this->openReception();
        $this->claimOn($reception);
        $budgetId = $this->sentBudget($reception);

        $this->register($budgetId, [['decision' => 'partial', 'authorized_total' => 300000], ['decision' => 'not_covered']])
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.rejection_reason', 'items.1.rejection_reason']);
        $this->register($budgetId, [['rejection_reason' => 'price_adjusted']])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.rejection_reason');
        $this->register($budgetId, [['decision' => 'not_covered', 'rejection_reason' => 'todo']])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.rejection_reason');
        $this->register($budgetId, [['decision' => 'not_covered', 'rejection_reason' => 'other']])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.notes');

        $items = $this->register($budgetId, [
            ['decision' => 'partial', 'authorized_total' => 300000, 'rejection_reason' => 'price_adjusted'],
            ['decision' => 'not_covered', 'rejection_reason' => 'other', 'notes' => 'El perito la considera estética.'],
        ])->assertCreated()->json('data.items');

        $this->assertSame(['value' => 'price_adjusted', 'label' => 'Precio o tarifa ajustados por la aseguradora'], $items[0]['rejection_reason']);
        $this->assertSame('other', $items[1]['rejection_reason']['value']);

        // Las líneas anteriores a SIN-03 quedan sin motivo y se siguen leyendo.
        $authorization = InsurerAuthorization::where('budget_id', $budgetId)->firstOrFail();
        DB::table('insurer_authorization_items')->where('insurer_authorization_id', $authorization->id)->update(['rejection_reason' => null]);
        $this->getJson("/api/budgets/{$budgetId}/insurer-authorizations/{$authorization->id}")->assertOk()
            ->assertJsonPath('data.items.0.rejection_reason', null)
            ->assertJsonPath('data.items.1.decision.value', 'not_covered');
    }

    public function test_the_insurer_validity_term_is_editable_with_insurers_update(): void
    {
        $this->actingAsAdmin();
        $insurerId = $this->insurer();

        $this->patchJson("/api/insurers/{$insurerId}", ['authorization_validity_days' => 0])->assertUnprocessable()->assertJsonValidationErrors('authorization_validity_days');
        $this->patchJson("/api/insurers/{$insurerId}", ['authorization_validity_days' => 366])->assertUnprocessable()->assertJsonValidationErrors('authorization_validity_days');
        $this->patchJson("/api/insurers/{$insurerId}", ['authorization_validity_days' => 30])->assertOk()->assertJsonPath('data.authorization_validity_days', 30);
        $this->getJson("/api/insurers/{$insurerId}")->assertJsonPath('data.authorization_validity_days', 30);
        $this->patchJson("/api/insurers/{$insurerId}", ['authorization_validity_days' => null])->assertOk()->assertJsonPath('data.authorization_validity_days', null);

        $this->actingAsRole('jefe-taller');
        $this->patchJson("/api/insurers/{$insurerId}", ['authorization_validity_days' => 15])->assertForbidden();
    }
}
