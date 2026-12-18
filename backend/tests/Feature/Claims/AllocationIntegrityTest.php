<?php

namespace Tests\Feature\Claims;

use App\Models\Insurer;
use App\Models\InvoiceStamp;
use App\Models\Reception;
use App\Services\AllocationIntegrityService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Regresión de R-1 (SIN-05, historial 2.184): ninguna porción del reparto queda facturada dos veces. Las invariantes
 * I-1 a I-5 de `AllocationIntegrityService` se comprueban en cada paso del ciclo, con la aprobación de un segundo
 * usuario (SEG-04) y con el deducible de dos OT del mismo siniestro; y el servicio y el comando detectan cada una rota.
 */
class AllocationIntegrityTest extends ClaimTestCase
{
    /** Reparto del Ejemplo 1 confirmado: aseguradora 1.800.000 y dueño 970.000 (sin IVA). */
    private function confirmedExample(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }
        [$workOrder, , $claim] = $this->completedClaimWorkOrder();
        $allocation = $this->postJson($this->url($workOrder))->assertCreated()->json('data');
        $this->postJson($this->url($workOrder, $allocation['id'], 'confirm'))->assertOk();

        return [$workOrder, $allocation, $claim, Insurer::findOrFail($claim->insurer_id)->client_id, Reception::findOrFail($workOrder['reception_id'])->client_id];
    }

    private function issuedInvoice(array $workOrder, array $allocation, int $clientId): array
    {
        $draft = $this->postJson($this->url($workOrder, $allocation['id'], 'invoices'), ['client_id' => $clientId])->assertCreated()->json('data');

        return $this->postJson("/api/invoices/{$draft['id']}/issue")->assertOk()->json('data');
    }

    private function creditAll(array $invoice, string $number): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/credit-notes", [
            'number' => $number,
            'stamp_number' => '12345678',
            'issue_date' => now()->toDateString(),
            'reason' => 'La aseguradora pidió refacturar.',
            'reason_code' => 'insurer_adjustment',
            'items' => collect($invoice['items'])->map(fn ($item) => ['invoice_item_id' => $item['id'], 'amount' => (int) $item['total']])->all(),
        ])->assertCreated()->json('data');
    }

    private function newVersion(array $workOrder): array
    {
        $draft = $this->postJson($this->url($workOrder))->assertCreated()->json('data');
        $this->postJson($this->url($workOrder, $draft['id'], 'confirm'))->assertOk();

        return $draft;
    }

    private function assertIntact(string $step): void
    {
        $this->assertSame([], app(AllocationIntegrityService::class)->findings(), "Invariantes rotas después de: {$step}.");
    }

    /** @return string[] */
    private function brokenInvariants(): array
    {
        return collect(app(AllocationIntegrityService::class)->findings())->pluck('invariant')->unique()->sort()->values()->all();
    }

    public function test_the_invariants_hold_through_the_whole_cycle(): void
    {
        $this->actingAsAdmin();
        [$workOrder, $allocation, , $insurerClientId, $ownerClientId] = $this->confirmedExample();
        $this->assertIntact('confirmar el reparto');

        $insurer = $this->issuedInvoice($workOrder, $allocation, $insurerClientId);
        $owner = $this->issuedInvoice($workOrder, $allocation, $ownerClientId);
        $this->assertIntact('emitir las dos facturas');

        $payment = $this->postJson("/api/invoices/{$owner['id']}/payments", ['amount' => 1067000, 'method' => 'cash', 'amount_received' => 1067000])->assertCreated()->json('data');
        $this->assertIntact('cobrar al dueño');

        // Con el reparto vigente, la nota de crédito se anula y se vuelve a cargar.
        $first = $this->creditAll($insurer, '001-002-0000001');
        $this->postJson("/api/invoices/{$insurer['id']}/credit-notes/{$first['id']}/cancel", ['reason' => 'Se cargó mal.'])->assertOk();
        $this->assertIntact('anular la nota con el reparto vigente');
        $this->creditAll($insurer, '001-002-0000002');

        // El dueño: se anula el pago y la factura.
        $this->postJson("/api/payments/{$payment['id']}/cancel", ['reason' => 'Se cobró de más.'])->assertOk();
        $this->postJson("/api/invoices/{$owner['id']}/cancel", ['reason' => 'Se refactura.'])->assertOk();
        $this->assertIntact('acreditar a la aseguradora y anular la del dueño');

        // Nueva versión y nueva facturación: la sustituida queda sin facturado neto.
        $second = $this->newVersion($workOrder);
        $this->assertIntact('confirmar la versión nueva');
        $this->issuedInvoice($workOrder, $second, $insurerClientId);
        $this->issuedInvoice($workOrder, $second, $ownerClientId);
        $this->assertIntact('facturar la versión nueva');

        // La factura vigente del cliente impide otra de la misma versión (I-4).
        $this->postJson($this->url($workOrder, $second['id'], 'invoices'), ['client_id' => $ownerClientId])
            ->assertStatus(409)->assertJsonPath('error_code', 'WORK_ORDER_ALREADY_INVOICED');
        $this->assertIntact('intentar una segunda factura');
    }

    public function test_r1_is_rejected_also_when_the_cancellation_is_approved_later(): void
    {
        $requester = $this->actingAsAdmin();
        $approver = $this->actingAsAdmin();
        Sanctum::actingAs($requester);
        $this->patchJson('/api/operation-policies/credit_note_cancel', ['mode' => 'second_user'])->assertOk();

        [$workOrder, $allocation, , $insurerClientId] = $this->confirmedExample();
        $insurer = $this->issuedInvoice($workOrder, $allocation, $insurerClientId);
        $note = $this->creditAll($insurer, '001-002-0000001');

        // SEG-04: la anulación queda pendiente; mientras tanto se sustituye el reparto (la nota dejó la versión en 0).
        $approvalId = $this->postJson("/api/invoices/{$insurer['id']}/credit-notes/{$note['id']}/cancel", ['reason' => 'Se cargó mal.'])
            ->assertStatus(202)->json('data.id');
        $this->newVersion($workOrder);

        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$approvalId}/approve")
            ->assertStatus(409)->assertJsonPath('error_code', 'CREDIT_NOTE_ALLOCATION_SUPERSEDED');
        $this->getJson("/api/operation-approvals/{$approvalId}")->assertOk()->assertJsonPath('data.status.value', 'pending');
        $this->getJson("/api/invoices/{$insurer['id']}/credit-notes/{$note['id']}")->assertOk()->assertJsonPath('data.status.value', 'registered');
        $this->assertIntact('aprobar la anulación con el reparto sustituido');
    }

    public function test_two_work_orders_of_a_claim_do_not_take_the_deductible_twice(): void
    {
        $this->actingAsAdmin();
        config(['insurer.deductible_net_mode' => true]);
        $reception = $this->openReception();
        $this->postJson('/api/claims', $this->claimBody($reception->id, $this->insurer(), [
            'deductible_amount' => 220000, 'deductible_billing_mode' => 'net_of_deductible', 'deductible_includes_tax' => true,
        ]))->assertCreated();
        [$first] = $this->completedClaimWorkOrder(reception: $reception);
        [$second] = $this->completedClaimWorkOrder(reception: $reception);

        // Los dos borradores se generan antes de confirmar ninguno: cada uno propone el deducible entero.
        $drafts = collect([$first, $second])->map(fn (array $workOrder) => $this->postJson($this->url($workOrder))
            ->assertCreated()->assertJsonPath('data.deductible_amount', '220000.00')->json('data'));

        $this->postJson($this->url($first, $drafts[0]['id'], 'confirm'))->assertOk();
        $this->postJson($this->url($second, $drafts[1]['id'], 'confirm'))
            ->assertStatus(422)->assertJsonPath('error_code', 'ALLOCATION_DEDUCTIBLE_EXCEEDS_CLAIM');
        $this->assertIntact('confirmar el deducible en una sola OT');
    }

    public function test_each_broken_invariant_is_reported_by_the_service_and_the_command(): void
    {
        $this->actingAsAdmin();
        [$workOrder, $allocation, $claim, $insurerClientId] = $this->confirmedExample();
        $insurer = $this->issuedInvoice($workOrder, $allocation, $insurerClientId);
        $note = $this->creditAll($insurer, '001-002-0000001');
        $second = $this->newVersion($workOrder);
        $this->assertIntact('preparar los datos');
        $this->artisan('claims:check-allocations', ['--tenant' => TestCase::TEST_TENANT_ID])
            ->expectsOutputToContain('sin hallazgos')
            ->assertExitCode(0);

        // I-2: la nota anulada por fuera de la API, como antes de INT-01.
        DB::table('invoice_credit_notes')->where('id', $note['id'])->update(['status' => 'cancelled']);
        $this->assertSame(['I-2'], $this->brokenInvariants());
        $this->artisan('claims:check-allocations', ['--tenant' => TestCase::TEST_TENANT_ID])
            ->expectsOutputToContain('1 hallazgo(s)')
            ->assertExitCode(1);

        // I-1: dos borradores de la misma OT. I-3: la factura de la sustituida supera una porción achicada. I-4: una
        // segunda factura vigente del mismo cliente. I-5: un deducible confirmado mayor al del siniestro.
        $draft = (array) DB::table('work_order_allocations')->where('id', $second['id'])->first();
        unset($draft['id']);
        foreach ([98, 99] as $version) {
            DB::table('work_order_allocations')->insert([...$draft, 'version' => $version, 'status' => 'draft',
                'confirmed_at' => null, 'confirmed_by' => null]);
        }
        $line = DB::table('work_order_allocation_lines')->where('work_order_allocation_id', $allocation['id'])
            ->where('client_id', $insurerClientId)->orderBy('id')->first();
        DB::table('work_order_allocation_lines')->where('id', $line->id)->update(['amount' => 1]);
        $copy = (array) DB::table('invoices')->where('id', $insurer['id'])->first();
        unset($copy['id']);
        DB::table('invoices')->insert([...$copy, 'status' => 'draft', 'number' => null]);
        DB::table('work_order_allocations')->where('id', $second['id'])->update(['deductible_amount' => 100]);
        $this->assertSame(['I-1', 'I-2', 'I-3', 'I-4', 'I-5'], $this->brokenInvariants());
        $this->assertSame($claim->code, collect(app(AllocationIntegrityService::class)->findings())->firstWhere('invariant', 'I-5')['claim']);
    }

    public function test_the_command_refuses_an_unknown_workshop(): void
    {
        $this->artisan('claims:check-allocations', ['--tenant' => 999999])
            ->expectsOutputToContain('no existe')
            ->assertExitCode(1);
    }
}
