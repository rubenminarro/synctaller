<?php

namespace Tests\Feature\Insurers;

use App\Enums\InvoiceRecipientType;
use App\Models\Budget;
use App\Models\Claim;
use App\Models\Insurer;
use App\Models\InsurerAuthorization;
use App\Models\WorkOrderAllocation;
use App\Services\AllocationBillingService;
use App\Services\OwnerShareService;
use App\Services\ReportService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Claims\ClaimTestCase;

/**
 * Reportes de siniestros y de aseguradoras con los datos leídos en lote (R-5, docs/diseno-r5.md, sección 3.3): la cantidad de
 * consultas no depende de cuántos siniestros ni aseguradoras hay, y lo leído en lote da lo mismo que leído de a uno.
 */
class ClaimReportsBatchTest extends ClaimTestCase
{
    /** Siniestro con el reparto confirmado y la factura de la aseguradora emitida. */
    private function invoicedClaim(): Claim
    {
        [$workOrder, , $claim] = $this->completedClaimWorkOrder();
        $allocation = $this->postJson($this->url($workOrder))->assertCreated()->json('data');
        $this->postJson($this->url($workOrder, $allocation['id'], 'confirm'))->assertOk();
        $id = $this->postJson($this->url($workOrder, $allocation['id'], 'invoices'), ['client_id' => Insurer::findOrFail($claim->insurer_id)->client_id])
            ->assertCreated()
            ->json('data.id');
        $this->postJson("/api/invoices/{$id}/issue")->assertOk();

        return $claim;
    }

    private function queries(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_the_queries_do_not_grow_with_the_claims(): void
    {
        $this->actingAsAdmin();
        $this->createStamp()->assertCreated();
        $period = 'date_from='.now()->subMonth()->toDateString().'&date_to='.now()->toDateString();
        // Cada siniestro es de otra aseguradora.
        $this->invoicedClaim();
        $this->invoicedClaim();
        // La primera petición carga los permisos.
        $this->queries("/api/reports/claims?{$period}");
        $claims = $this->queries("/api/reports/claims?{$period}");
        $insurers = $this->queries("/api/reports/insurers?{$period}");

        for ($i = 0; $i < 4; $i++) {
            $this->invoicedClaim();
        }

        $this->assertSame($claims, $this->queries("/api/reports/claims?{$period}"));
        $this->assertSame($insurers, $this->queries("/api/reports/insurers?{$period}"));

        // Cada fila sale de su propio siniestro: todos son el Ejemplo 1.
        $rows = $this->getJson("/api/reports/claims?{$period}")->assertOk()->assertJsonCount(6, 'data.claims')->json('data.claims');
        foreach ($rows as $row) {
            $this->assertSame(
                ['2600000.00', '1800000.00', '950000.00', '1800000.00', '1980000.00'],
                [$row['budgeted_insurer'], $row['authorized_total'], $row['accepted_owner_amount'], $row['allocated_insurer'], $row['balance_insurer']]
            );
        }
    }

    public function test_reasons_and_profitability_of_each_insurer_match_its_own_report(): void
    {
        $this->actingAsAdmin();
        $this->createStamp()->assertCreated();
        $claims = [$this->invoicedClaim(), $this->invoicedClaim(), $this->invoicedClaim()];
        // Dos siniestros de la primera aseguradora y uno de la segunda, con un motivo menos.
        DB::table('claims')->where('id', $claims[2]->id)->update(['insurer_id' => $claims[0]->insurer_id]);
        DB::table('insurer_authorization_items')
            ->whereIn('insurer_authorization_id', InsurerAuthorization::where('claim_id', $claims[1]->id)->pluck('id'))
            ->where('decision', 'partial')
            ->update(['decision' => 'authorized']);
        $url = '/api/reports/insurers?date_from='.now()->subMonth()->toDateString().'&date_to='.now()->toDateString();

        $report = $this->getJson($url)->assertOk()->json('data');
        $this->assertSame(3, $report['profitability']['totals']['work_orders_count']);

        foreach ([[$claims[0]->insurer_id, 2, 2], [$claims[1]->insurer_id, 1, 1]] as [$insurerId, $workOrders, $reasons]) {
            $own = $this->getJson("{$url}&insurer_id={$insurerId}")->assertOk()->json('data');
            $of = fn (array $rows) => array_values(array_filter($rows, fn (array $row) => $row['insurer_id'] === $insurerId));
            $this->assertSame($own['rejection_reasons_by_insurer'], $of($report['rejection_reasons_by_insurer']));
            $this->assertSame($own['profitability']['insurers'], $of($report['profitability']['insurers']));
            $this->assertCount($reasons, $own['rejection_reasons']);
            $this->assertSame($workOrders, $own['profitability']['totals']['work_orders_count']);
        }
    }

    public function test_receivables_by_client_match_the_receivables_report(): void
    {
        $this->actingAsAdmin();
        $this->createStamp()->assertCreated();
        $first = $this->invoicedClaim();
        $this->travel(45)->days();
        $this->invoicedClaim();
        $invoice = DB::table('invoices')->where('client_id', Insurer::findOrFail($first->insurer_id)->client_id)->value('id');
        $this->postJson("/api/invoices/{$invoice}/payments", ['amount' => 80000, 'method' => 'cash'])->assertCreated();

        $reports = app(ReportService::class);
        $expected = $reports->receivables(InvoiceRecipientType::INSURER);
        $grouped = $reports->receivablesByClient(InvoiceRecipientType::INSURER);

        $this->assertSame($expected['as_of'], $grouped['as_of']);
        $this->assertSame($expected['totals'], $grouped['totals']);
        $this->assertCount(2, $grouped['clients']);
        $this->assertSame($expected['clients']->pluck('client_id')->all(), $grouped['clients']->pluck('client_id')->all());

        foreach ($grouped['clients'] as $i => $client) {
            $this->assertSame($reports->receivables(null, $client['client_id'])['totals'], $client['totals']);
            $this->assertSame($expected['clients'][$i]['max_days_overdue'], $client['max_days_overdue']);
        }

        // El reporte de aseguradoras muestra ese bloque.
        $block = $this->getJson('/api/reports/insurers')->assertOk()->json('data.receivables_as_of_today');
        $this->assertSame($grouped['clients']->pluck('totals.balance')->all(), array_column($block['insurers'], 'balance'));
    }

    public function test_two_claims_of_one_reception_keep_their_own_data(): void
    {
        $this->actingAsAdmin();
        [, $budget, $claim] = $this->completedClaimWorkOrder();
        // La recepción tuvo antes otro siniestro, cancelado, con su propia autorización.
        $cancelled = Claim::findOrFail(DB::table('claims')->insertGetId([
            ...collect((array) DB::table('claims')->find($claim->id))->except('id')->all(), 'code' => 'SIN-CANCELADO', 'status' => 'cancelled',
        ]));
        DB::table('insurer_authorizations')->insert([
            ...collect((array) DB::table('insurer_authorizations')->where('budget_id', $budget->id)->first())->except('id')->all(),
            'claim_id' => $cancelled->id, 'version' => 2, 'status' => 'invalidated', 'authorized_total' => 1,
        ]);
        // Vencida y sin que la OT haya empezado: avisa solo el siniestro abierto.
        InsurerAuthorization::where('claim_id', $claim->id)->toBase()->update(['valid_until' => now()->subDay()->toDateString()]);
        DB::table('work_orders')->where('budget_id', $budget->id)->update(['status' => 'pending']);

        $period = 'date_from='.now()->subMonth()->toDateString().'&date_to='.now()->toDateString();
        $rows = collect($this->getJson("/api/reports/claims?{$period}")->assertOk()->json('data.claims'))->keyBy('claim_id');

        $this->assertSame('1800000.00', $rows[$claim->id]['authorized_total']);
        $this->assertSame('0.00', $rows[$cancelled->id]['authorized_total']);

        foreach ([$claim, $cancelled] as $each) {
            $alerts = $this->getJson("/api/claims/{$each->id}/summary")->assertOk()->json('data.alerts');
            $this->assertSame($each->is($claim), collect($alerts)->contains(fn (string $alert) => str_contains($alert, $budget->code)));
        }
    }

    public function test_batch_reads_match_the_single_ones(): void
    {
        $this->actingAsAdmin();
        $this->createStamp()->assertCreated();
        $claim = $this->invoicedClaim();
        [$other] = $this->completedClaimWorkOrder();
        $allocation = $this->postJson($this->url($other))->assertCreated()->json('data');
        $this->postJson($this->url($other, $allocation['id'], 'confirm'))->assertOk();
        // Sin las porciones del dueño, el primer reparto queda facturado entero.
        DB::table('work_order_allocation_lines')
            ->whereIn('work_order_allocation_id', DB::table('work_order_allocations')->where('claim_id', $claim->id)->select('id'))
            ->where('portion_type', '!=', 'insurer_covered')
            ->delete();

        $billing = app(AllocationBillingService::class);
        $allocations = WorkOrderAllocation::with('lines')->orderBy('id')->get();
        $this->assertSame([true, false], $billing->fullyInvoiced($allocations)->values()->all());
        $this->assertSame([true, false], $allocations->map(fn ($each) => $billing->isFullyInvoiced($each))->all());

        // Última aceptación: la re-aceptación posterior, y no un rechazo más nuevo.
        $budgets = Budget::orderBy('id')->get();
        $base = collect((array) DB::table('budget_client_acceptances')->where('budget_id', $budgets[0]->id)->first())->except('id')->all();
        DB::table('budget_client_acceptances')->insert([...$base, 'kind' => 're_acceptance', 'owner_amount' => 970000, 'decided_at' => now()->addMinute()]);
        DB::table('budget_client_acceptances')->insert([...$base, 'kind' => 'rejection', 'owner_amount' => 1, 'decided_at' => now()->addMinutes(2)]);

        $ownerShare = app(OwnerShareService::class);
        $last = $ownerShare->lastAcceptances($budgets->modelKeys());
        $this->assertSame('970000.00', $last[$budgets[0]->id]->owner_amount);
        $this->assertSame('950000.00', $last[$budgets[1]->id]->owner_amount);
        $this->assertTrue($ownerShare->lastAcceptance($budgets[0])->is($last[$budgets[0]->id]));
    }
}
