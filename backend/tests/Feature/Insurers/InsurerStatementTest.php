<?php

namespace Tests\Feature\Insurers;

use App\Models\Claim;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\InvoiceStamp;
use App\Models\Reception;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Claims\ClaimTestCase;

/**
 * Estado de cuenta por aseguradora (ASE-01, docs/diseno-ase.md, reglas 1 a 7): el del cliente de la aseguradora, con el
 * mismo saldo, el siniestro de cada factura, la antigüedad, el saldo por siniestro y el plazo de pago; CSV y PDF;
 * aseguradora inactiva sí, eliminada `404`; permiso `insurers.statement` solo para el administrador y el cajero.
 * Usa el Ejemplo 1: la factura de la aseguradora es de 1.980.000 con IVA, a crédito.
 */
class InsurerStatementTest extends ClaimTestCase
{
    /**
     * Factura emitida de la aseguradora por el reparto del siniestro, y otra a su nombre sin siniestro, al contado.
     *
     * @return array{0: Insurer, 1: Claim, 2: array, 3: array} aseguradora, siniestro, factura del siniestro y factura sin siniestro
     */
    private function insurerWithDebt(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        [$workOrder, , $claim] = $this->completedClaimWorkOrder();
        $insurer = Insurer::findOrFail($claim->insurer_id);
        $allocation = $this->postJson($this->url($workOrder))->assertCreated()->json('data');
        $this->postJson($this->url($workOrder, $allocation['id'], 'confirm'))->assertOk();
        $id = $this->postJson($this->url($workOrder, $allocation['id'], 'invoices'), ['client_id' => $insurer->client_id])->assertCreated()->json('data.id');
        $claimInvoice = $this->postJson("/api/invoices/{$id}/issue")->assertOk()->json('data');

        $direct = $this->readyInvoice();
        DB::table('invoices')->where('id', $direct['id'])->update(['client_id' => $insurer->client_id]);
        $direct = $this->postJson("/api/invoices/{$direct['id']}/issue")->assertOk()->json('data');

        return [$insurer, $claim, $claimInvoice, $direct];
    }

    public function test_the_statement_is_the_insurer_client_statement_with_the_claim_of_each_invoice(): void
    {
        $this->actingAsAdmin();
        [$insurer, $claim, $claimInvoice, $direct] = $this->insurerWithDebt();
        $insurer->update(['payment_term_days' => 30]);
        $reception = Reception::with(['vehicle', 'client'])->findOrFail($claim->reception_id);
        $directTotal = Decimal::of(Invoice::findOrFail($direct['id'])->total, 2);

        // 45 días después: la factura del siniestro (crédito a 30 días) tiene 15 de atraso; la directa, 45.
        $this->travel(45)->days();

        $client = $this->getJson("/api/clients/{$insurer->client_id}/statement")->assertOk()->json('data');
        $statement = $this->getJson("/api/insurers/{$insurer->id}/statement")
            ->assertOk()
            ->assertJsonPath('message', 'Estado de cuenta obtenido correctamente.')
            ->assertJsonPath('data.insurer.id', $insurer->id)
            ->assertJsonPath('data.insurer.code', $insurer->code)
            ->assertJsonPath('data.insurer.payment_term_days', 30)
            ->assertJsonPath('data.insurer.billing_recipient.source', 'client')
            ->assertJsonPath('data.client.id', $insurer->client_id)
            ->assertJsonPath('data.summary.payment_term_days', 30)
            ->json('data');

        // Sin saldos propios: lo mismo que el estado de cuenta del cliente y que cuentas por cobrar.
        foreach (['opening_balance', 'total_debit', 'total_credit', 'closing_balance'] as $key) {
            $this->assertSame($client[$key], $statement[$key], $key);
        }
        foreach (['balance', 'overdue', 'pending_invoices_count', 'max_days_overdue', 'credit_available'] as $key) {
            $this->assertSame($client['summary'][$key], $statement['summary'][$key], $key);
        }
        $receivables = $this->getJson("/api/reports/receivables?client_id={$insurer->client_id}")->assertOk()->json('data.totals');
        $this->assertSame($receivables['balance'], $statement['summary']['balance']);
        $this->assertSame(bcadd('1980000.00', $directTotal, 2), $statement['summary']['balance']);

        // Antigüedad por tramos, como el reporte.
        $this->assertSame([
            'not_overdue' => '0.00',
            'days_1_30' => '1980000.00',
            'days_31_60' => $receivables['days_31_60'],
            'days_61_90' => '0.00',
            'days_over_90' => '0.00',
        ], $statement['summary']['aging']);
        $this->assertSame($receivables['days_1_30'], $statement['summary']['aging']['days_1_30']);

        // El siniestro en los movimientos y en las facturas pendientes; null sin siniestro.
        $expectedClaim = [
            'id' => $claim->id,
            'code' => $claim->code,
            'claim_number' => $claim->claim_number,
            'policy_number' => $claim->policy_number,
            'plate' => $reception->vehicle->plate,
            'insured_name' => $reception->client->display_name,
        ];
        $movements = collect($statement['movements'])->keyBy('invoice_id');
        $this->assertSame($expectedClaim, $movements[$claimInvoice['id']]['claim']);
        $this->assertNull($movements[$direct['id']]['claim']);
        $pending = collect($statement['pending_invoices'])->keyBy('invoice_id');
        $this->assertSame($expectedClaim, $pending[$claimInvoice['id']]['claim']);
        $this->assertSame(15, $pending[$claimInvoice['id']]['days_overdue']);
        $this->assertNull($pending[$direct['id']]['claim']);
        // El número de la aseguradora también en las facturas pendientes de cuentas por cobrar (formulario del lote).
        $this->assertSame($claim->claim_number, $pending[$claimInvoice['id']]['claim_number']);
        $this->assertNull($pending[$direct['id']]['claim_number']);

        // Saldo por siniestro: el siniestro primero y "sin siniestro" al final.
        $this->assertCount(2, $statement['by_claim']);
        $this->assertSame($expectedClaim, $statement['by_claim'][0]['claim']);
        $this->assertSame(1, $statement['by_claim'][0]['invoices_count']);
        $this->assertSame('1980000.00', $statement['by_claim'][0]['balance']);
        $this->assertSame('1980000.00', $statement['by_claim'][0]['overdue']);
        $this->assertSame(15, $statement['by_claim'][0]['max_days_overdue']);
        $this->assertNull($statement['by_claim'][1]['claim']);
        $this->assertSame($directTotal, $statement['by_claim'][1]['balance']);
        $this->assertSame(45, $statement['by_claim'][1]['max_days_overdue']);
    }

    public function test_the_statement_exports_to_csv_and_pdf_with_the_claim(): void
    {
        $this->actingAsAdmin();
        [$insurer, $claim, $claimInvoice] = $this->insurerWithDebt();
        $from = now()->subMonth()->toDateString();
        $to = now()->toDateString();

        $csv = $this->get("/api/insurers/{$insurer->id}/statement?format=csv&date_from={$from}&date_to={$to}")
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition', "attachment; filename=\"estado-de-cuenta-aseguradora-{$insurer->id}_{$from}_{$to}.csv\"")
            ->getContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('"Estado de cuenta de la aseguradora"', $csv);
        $this->assertStringContainsString("Código;{$insurer->code}", $csv);
        $this->assertStringContainsString('Fecha;Documento;Factura;Siniestro;"N.º de siniestro";Chapa;Descripción;Debe;Haber;Saldo', $csv);
        $this->assertStringContainsString("{$claimInvoice['number']};{$claim->code};{$claim->claim_number}", $csv);
        $this->assertStringContainsString('"Saldo por siniestro"', $csv);
        $this->assertStringContainsString('"Sin siniestro"', $csv);

        $pdf = $this->get("/api/insurers/{$insurer->id}/statement?format=pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', "attachment; filename=\"estado-de-cuenta-aseguradora-{$insurer->id}.pdf\"")
            ->getContent();

        $this->assertStringStartsWith('%PDF', $pdf);
    }

    /**
     * R-5, docs/diseno-r5.md, sección 4: en el de la aseguradora también cuentan las filas de "Saldo por siniestro".
     */
    public function test_the_pdf_is_rejected_with_more_than_250_rows(): void
    {
        $this->actingAsAdmin();
        [$insurer, , $claimInvoice] = $this->insurerWithDebt();
        $this->postJson("/api/invoices/{$claimInvoice['id']}/payments", ['amount' => 1, 'method' => 'cash'])->assertCreated();
        $payment = collect((array) DB::table('payments')->where('invoice_id', $claimInvoice['id'])->first())->except('id')->all();
        $repeat = fn (int $times) => DB::table('payments')->insert(array_map(fn () => [...$payment, 'receipt_number' => 'R5-'.($n = self::uniqueDigits()), 'receipt_sequence' => 900000 + (int) $n], range(1, $times)));

        // 3 movimientos, 2 pendientes y 2 filas por siniestro: con 243 cobros más son 250.
        $repeat(243);
        $this->get("/api/insurers/{$insurer->id}/statement?format=pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $repeat(1);
        $this->get("/api/insurers/{$insurer->id}/statement?format=pdf")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonPath('message', 'El estado de cuenta tiene 251 filas y el PDF admite hasta 250. Elija un período más corto o descargue el CSV.');
        $this->get("/api/insurers/{$insurer->id}/statement?format=csv")->assertOk();
    }

    public function test_the_period_is_validated(): void
    {
        $this->actingAsAdmin();
        $insurer = $this->insurer();

        $this->getJson("/api/insurers/{$insurer}/statement?date_from=2026-12-10&date_to=2026-12-01")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors(['date_to']);
    }

    public function test_an_inactive_insurer_has_a_statement_and_a_deleted_one_does_not(): void
    {
        $this->actingAsAdmin();
        $insurer = Insurer::findOrFail($this->insurer());

        $this->postJson("/api/insurers/{$insurer->id}/deactivate")->assertOk();
        $this->getJson("/api/insurers/{$insurer->id}/statement")->assertOk()->assertJsonPath('data.insurer.status.value', 'inactive');

        $insurer->delete();
        $this->getJson("/api/insurers/{$insurer->id}/statement")->assertNotFound();
        // Su cliente conserva el estado de cuenta.
        $this->getJson("/api/clients/{$insurer->client_id}/statement")->assertOk();
    }

    public function test_only_the_administrator_and_the_cashier_see_the_statement(): void
    {
        $this->actingAsAdmin();
        $insurer = $this->insurer();

        $this->actingAsRole('cajero');
        $this->getJson("/api/insurers/{$insurer}/statement")->assertOk();
        $this->get("/api/insurers/{$insurer}/statement?format=pdf")->assertOk();

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson("/api/insurers/{$insurer}/statement")->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
        }
    }

    /**
     * La migración da los dos permisos de la Fase 5 a los roles de un taller ya creado, según la matriz; se revierte y
     * repetirla no duplica nada.
     */
    public function test_the_migration_applies_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000118_add_insurer_finance_permissions.php');
        $names = ['insurers.statement', 'reports.insurers'];
        $has = fn (string $role, string $name) => Role::findByName($role, 'api')->fresh()->permissions->pluck('name')->contains($name);

        $migration->down();
        $this->assertSame(0, Permission::whereIn('name', $names)->count());

        $migration->up();
        $migration->up();

        $this->assertSame(2, Permission::whereIn('name', $names)->count());

        foreach ($names as $name) {
            $this->assertTrue($has('administrador', $name), $name);
            $this->assertTrue($has('cajero', $name), $name);

            foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
                $this->assertFalse($has($role, $name), "{$role} {$name}");
            }
        }
    }
}
