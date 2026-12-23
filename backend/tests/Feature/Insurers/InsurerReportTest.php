<?php

namespace Tests\Feature\Insurers;

use App\Models\Budget;
use App\Models\Claim;
use App\Models\Insurer;
use App\Models\InvoiceStamp;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Claims\ClaimTestCase;

/**
 * Reporte de aseguradoras (ASE-03, docs/diseno-ase.md, reglas 15 a 24). Usa el Ejemplo 1: a la aseguradora se le
 * presupuestan 2.600.000 y autoriza 1.800.000 (sin IVA); la chapería queda parcial por precio (1.000.000 presupuestado)
 * y la pintura no cubierta por daño preexistente (600.000); la factura de la aseguradora es de 1.980.000 con IVA.
 */
class InsurerReportTest extends ClaimTestCase
{
    /** @return array{0: Claim, 1: array} siniestro y factura emitida de la aseguradora */
    private function invoicedClaim(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        [$workOrder, , $claim] = $this->completedClaimWorkOrder();
        $allocation = $this->postJson($this->url($workOrder))->assertCreated()->json('data');
        $this->postJson($this->url($workOrder, $allocation['id'], 'confirm'))->assertOk();
        $id = $this->postJson($this->url($workOrder, $allocation['id'], 'invoices'), ['client_id' => Insurer::findOrFail($claim->insurer_id)->client_id])
            ->assertCreated()
            ->json('data.id');

        return [$claim, $this->postJson("/api/invoices/{$id}/issue")->assertOk()->json('data')];
    }

    private function period(): string
    {
        return 'date_from='.now()->subMonth()->toDateString().'&date_to='.now()->toDateString();
    }

    public function test_the_report_computes_amounts_authorization_times_reasons_and_collection_days(): void
    {
        $this->actingAsAdmin();
        [$claim, $invoice] = $this->invoicedClaim();
        $insurer = Insurer::with('client')->findOrFail($claim->insurer_id);
        $insurer->update(['payment_term_days' => 30]);
        $period = $this->period();

        $report = $this->getJson("/api/reports/insurers?{$period}")
            ->assertOk()
            ->assertJsonPath('message', 'Reporte de aseguradoras obtenido correctamente.')
            ->json('data');

        $row = $report['insurers'][0];
        $this->assertCount(1, $report['insurers']);
        $this->assertSame($insurer->id, $row['insurer_id']);
        $this->assertSame($insurer->code, $row['insurer_code']);
        $this->assertSame($insurer->client->display_name, $row['insurer_name']);
        $this->assertSame('Activa', $row['insurer_status']);
        $this->assertSame(30, $row['payment_term_days']);
        $this->assertSame(1, $row['claims_count']);
        $this->assertSame(1, $row['open_claims_count']);
        $this->assertSame('2600000.00', $row['budgeted_insurer']);
        $this->assertSame('1800000.00', $row['authorized_total']);
        $this->assertSame('69.23', $row['authorized_percentage']);
        $this->assertSame('800000.00', $row['authorization_difference']);
        $this->assertSame('1980000.00', $row['invoiced_insurer']);
        $this->assertSame('0.00', $row['collected_insurer']);
        $this->assertSame('1980000.00', $row['balance_insurer']);

        // Sin fecha de envío: el presupuesto queda "sin dato" y el promedio es null, nunca cero.
        $this->assertSame(0, $row['authorization_measured_count']);
        $this->assertSame(1, $row['authorization_without_data_count']);
        $this->assertNull($row['authorization_average_days']);

        // La factura con saldo no entra en los días de cobro: se cuenta aparte.
        $this->assertSame(0, $row['collection_measured_count']);
        $this->assertNull($row['collection_average_days']);
        $this->assertSame(1, $row['unsettled_invoices_count']);
        $this->assertSame(0, $row['unsettled_max_days_overdue']);

        // Los totales cuadran con reports/claims del mismo período.
        $claims = $this->getJson("/api/reports/claims?{$period}")->assertOk()->json('data.totals');
        foreach (['claims_count', 'budgeted_insurer', 'authorized_total', 'invoiced_insurer', 'collected_insurer', 'balance_insurer'] as $key) {
            $this->assertSame($claims[$key], $report['totals'][$key], $key);
        }
        $this->assertSame(1, $report['totals']['insurers_count']);

        // Motivos de rechazo, en el orden del enum, en total y por aseguradora.
        $this->assertSame([
            ['reason' => 'pre_existing_damage', 'reason_label' => 'Daño preexistente', 'lines_count' => 1, 'budgeted_total' => '600000.00'],
            ['reason' => 'price_adjusted', 'reason_label' => 'Precio o tarifa ajustados por la aseguradora', 'lines_count' => 1, 'budgeted_total' => '1000000.00'],
        ], $report['rejection_reasons']);
        $this->assertCount(2, $report['rejection_reasons_by_insurer']);
        $this->assertSame($insurer->id, $report['rejection_reasons_by_insurer'][0]['insurer_id']);

        // Cuentas por cobrar a hoy: las de reports/receivables con recipient_type=insurer.
        $receivables = $this->getJson('/api/reports/receivables?recipient_type=insurer')->assertOk()->json('data');
        $this->assertSame($receivables['totals'], $report['receivables_as_of_today']['totals']);
        $this->assertSame($insurer->id, $report['receivables_as_of_today']['insurers'][0]['insurer_id']);
        $this->assertSame('1980000.00', $report['receivables_as_of_today']['insurers'][0]['balance']);
        $this->assertSame('1980000.00', $report['receivables_as_of_today']['insurers'][0]['not_overdue']);

        // Enviado 4 días antes de la autorización: se mide. 10 días después se cobra todo: 10 días de cobro.
        $budget = Budget::where('reception_id', $claim->reception_id)->firstOrFail();
        DB::table('budgets')->where('id', $budget->id)->update(['insurer_sent_at' => now()->subDays(4)->toDateString()]);
        $this->travel(10)->days();
        $this->postJson("/api/invoices/{$invoice['id']}/payments", ['amount' => 1980000, 'method' => 'cash'])->assertCreated();

        $row = $this->getJson("/api/reports/insurers?{$period}")->assertOk()->json('data.insurers.0');
        $this->assertSame(1, $row['authorization_measured_count']);
        $this->assertSame(0, $row['authorization_without_data_count']);
        $this->assertSame('4.0', $row['authorization_average_days']);
        $this->assertSame(4, $row['authorization_min_days']);
        $this->assertSame(4, $row['authorization_max_days']);
        $this->assertSame(1, $row['collection_measured_count']);
        $this->assertSame('10.0', $row['collection_average_days']);
        $this->assertSame(0, $row['unsettled_invoices_count']);
        $this->assertNull($row['unsettled_max_days_overdue']);
        $this->assertSame('1980000.00', $row['collected_insurer']);
    }

    public function test_cancelled_claims_and_deleted_insurers_are_counted_and_the_filter_applies(): void
    {
        $this->actingAsAdmin();
        [$claim] = $this->invoicedClaim();
        $cancelled = $this->postJson('/api/claims', $this->claimBody($this->openReception()->id, $this->insurer()))->assertCreated()->json('data.id');
        $this->postJson("/api/claims/{$cancelled}/cancel", ['reason' => 'El cliente no hace el reclamo.'])->assertOk();
        $other = Insurer::findOrFail(Claim::findOrFail($cancelled)->insurer_id);
        $other->delete();
        $period = $this->period();

        $report = $this->getJson("/api/reports/insurers?{$period}")->assertOk()->json('data');
        $this->assertSame(2, $report['totals']['insurers_count']);
        $this->assertSame(2, $report['totals']['claims_count']);
        $this->assertSame(1, $report['totals']['cancelled_claims_count']);
        $deleted = collect($report['insurers'])->firstWhere('insurer_id', $other->id);
        $this->assertSame('Eliminada', $deleted['insurer_status']);
        $this->assertSame(1, $deleted['cancelled_claims_count']);
        $this->assertSame('0.00', $deleted['budgeted_insurer']);
        $this->assertNull($deleted['authorized_percentage']);

        // Con insurer_id: solo esa aseguradora, también en el bloque a hoy.
        $filtered = $this->getJson("/api/reports/insurers?{$period}&insurer_id={$claim->insurer_id}")->assertOk()->json('data');
        $this->assertCount(1, $filtered['insurers']);
        $this->assertSame($claim->insurer_id, $filtered['insurers'][0]['insurer_id']);
        $this->assertSame(1, $filtered['totals']['claims_count']);
        $this->assertSame('1980000.00', $filtered['receivables_as_of_today']['totals']['balance']);

        $this->getJson("/api/reports/insurers?{$period}&insurer_id={$other->id}")
            ->assertOk()
            ->assertJsonPath('data.receivables_as_of_today.insurers', [])
            ->assertJsonPath('data.receivables_as_of_today.totals.balance', '0.00');
    }

    public function test_a_period_without_claims_returns_zeros_and_empty_lists(): void
    {
        $this->actingAsAdmin();

        $report = $this->getJson('/api/reports/insurers?date_from=2020-01-01&date_to=2020-01-31')->assertOk()->json('data');

        $this->assertSame(['date_from' => '2020-01-01', 'date_to' => '2020-01-31'], $report['period']);
        $this->assertSame(0, $report['totals']['claims_count']);
        $this->assertSame('0.00', $report['totals']['budgeted_insurer']);
        $this->assertNull($report['totals']['authorized_percentage']);
        $this->assertNull($report['totals']['authorization_average_days']);
        $this->assertNull($report['totals']['collection_average_days']);
        $this->assertSame([], $report['insurers']);
        $this->assertSame([], $report['rejection_reasons']);
        $this->assertSame([], $report['profitability']['insurers']);
        $this->assertSame('0.00', $report['profitability']['totals']['sale_total']);

        $this->getJson('/api/reports/insurers?date_from=2026-12-10&date_to=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors(['date_to']);
        $this->getJson('/api/reports/insurers?insurer_id=abc')->assertUnprocessable()->assertJsonValidationErrors(['insurer_id']);
    }

    public function test_profitability_only_comes_with_view_economics_also_in_csv_and_pdf(): void
    {
        $this->actingAsAdmin();
        $this->invoicedClaim();
        $period = $this->period();

        $profitability = $this->getJson("/api/reports/insurers?{$period}")->assertOk()->json('data.profitability');
        $this->assertSame(1, $profitability['totals']['work_orders_count']);
        $this->assertSame(0, $profitability['totals']['without_closing_count']);
        $this->assertSame('2770000.00', $profitability['totals']['sale_total']);
        $this->assertSame($profitability['totals'], collect($profitability['insurers'][0])->except(['insurer_id', 'insurer_name'])->all());

        $csv = $this->get("/api/reports/insurers?{$period}&format=csv")
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="reporte-aseguradoras_'.now()->subMonth()->toDateString().'_'.now()->toDateString().'.csv"')
            ->getContent();
        $this->assertStringContainsString('"Reporte de aseguradoras"', $csv);
        $this->assertStringContainsString('"Motivos de rechazo"', $csv);
        $this->assertStringContainsString('"Por cobrar a hoy — Aseguradoras"', $csv);
        $this->assertStringContainsString('"Rentabilidad de las OT — Aseguradoras"', $csv);
        $this->assertStringStartsWith('%PDF', $this->get("/api/reports/insurers?{$period}&format=pdf")->assertOk()->getContent());

        // El cajero ve el reporte sin la rentabilidad, tampoco en el CSV.
        $this->actingAsRole('cajero');
        $this->getJson("/api/reports/insurers?{$period}")->assertOk()->assertJsonMissingPath('data.profitability');
        $this->assertStringNotContainsString('Rentabilidad', $this->get("/api/reports/insurers?{$period}&format=csv")->assertOk()->getContent());
        $this->get("/api/reports/insurers?{$period}&format=pdf")->assertOk();
    }

    public function test_only_the_administrator_and_the_cashier_see_the_report(): void
    {
        $this->actingAsRole('cajero');
        $this->getJson('/api/reports/insurers')->assertOk();

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/reports/insurers')->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
        }
    }
}
