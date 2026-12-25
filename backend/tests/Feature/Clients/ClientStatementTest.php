<?php

namespace Tests\Feature\Clients;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceStamp;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Claims\ClaimTestCase;

/**
 * Estado de cuenta del cliente (COB-05, docs/diseno-cob-cobranza.md, reglas 1 a 6): los movimientos de FAC-07 con las
 * facturas pendientes y un resumen a hoy que coincide con el reporte de cuentas por cobrar; CSV y PDF; permiso
 * `clients.statement` solo para el administrador y el cajero.
 */
class ClientStatementTest extends ClaimTestCase
{
    /**
     * Factura emitida del cliente indicado (o del suyo), a crédito si se pide.
     */
    private function issuedFor(?int $clientId = null, bool $credit = false): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $invoice = $this->readyInvoice();

        if ($clientId !== null) {
            DB::table('invoices')->where('id', $invoice['id'])->update(['client_id' => $clientId]);
        }

        if ($credit) {
            $this->patchJson("/api/invoices/{$invoice['id']}", ['condition' => 'credit', 'due_date' => now()->addDays(30)->toDateString()])->assertOk();
        }

        return $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    }

    private function pay(array $invoice, int $amount): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/payments", ['amount' => $amount, 'method' => 'cash'])->assertCreated()->json('data');
    }

    /**
     * Un cliente con una factura al contado sin cobrar (hoy) y otra a crédito emitida hace 50 días, vencida hace 20 y
     * con un pago parcial hace 40.
     *
     * @return array{0: int, 1: array, 2: array}
     */
    private function clientWithDebt(): array
    {
        $cash = $this->issuedFor();
        $clientId = $cash['client_id'];
        $credit = $this->issuedFor($clientId, credit: true);
        $payment = $this->pay($credit, 40000);

        DB::table('invoices')->where('id', $credit['id'])->update([
            'issue_date' => now()->subDays(50)->toDateString(),
            'due_date' => now()->subDays(20)->toDateString(),
        ]);
        DB::table('payments')->where('id', $payment['id'])->update(['payment_date' => now()->subDays(40)->toDateString()]);

        return [$clientId, $cash, $credit];
    }

    public function test_the_statement_matches_the_receivables_report_and_lists_pending_invoices(): void
    {
        $this->actingAsAdmin();
        [$clientId, $cash, $credit] = $this->clientWithDebt();

        // Otro cliente con deuda no aparece.
        $this->issuedFor();

        $statement = $this->getJson("/api/clients/{$clientId}/statement")
            ->assertOk()
            ->assertJsonPath('message', 'Estado de cuenta obtenido correctamente.')
            ->assertJsonPath('data.client.id', $clientId)
            ->assertJsonPath('data.client.display_name', Client::findOrFail($clientId)->display_name)
            ->assertJsonPath('data.from', null)
            ->assertJsonPath('data.as_of', now()->toDateString())
            ->json('data');

        $receivables = $this->getJson("/api/reports/receivables?client_id={$clientId}")->assertOk()->json('data');
        $creditBalance = Invoice::findOrFail($credit['id'])->balance();
        $total = bcadd(Invoice::findOrFail($cash['id'])->balance(), $creditBalance, 2);

        // Sin período: el saldo final del período es el saldo a hoy, el del reporte.
        $this->assertSame($total, $statement['closing_balance']);
        $this->assertSame($receivables['totals']['balance'], $statement['summary']['balance']);
        $this->assertSame($total, $statement['summary']['balance']);
        $this->assertSame($creditBalance, $statement['summary']['overdue']);
        $this->assertSame(2, $statement['summary']['pending_invoices_count']);
        $this->assertSame(20, $statement['summary']['max_days_overdue']);
        $this->assertSame(now()->subDays(20)->toDateString(), $statement['summary']['oldest_due_date']);

        $this->assertSame(['invoice', 'payment', 'invoice'], collect($statement['movements'])->pluck('type')->all());
        $this->assertSame($receivables['invoices'], $statement['pending_invoices']);
        $this->assertSame([$cash['id'], $credit['id']], collect($statement['pending_invoices'])->pluck('invoice_id')->all());
        $this->assertSame(20, $statement['pending_invoices'][1]['days_overdue']);
    }

    public function test_a_period_starts_with_its_opening_balance_and_the_summary_stays_at_today(): void
    {
        $this->actingAsAdmin();
        [$clientId, $cash, $credit] = $this->clientWithDebt();
        $from = now()->subDays(45)->toDateString();
        $to = now()->subDays(10)->toDateString();

        $statement = $this->getJson("/api/clients/{$clientId}/statement?date_from={$from}&date_to={$to}")
            ->assertOk()
            ->assertJsonPath('data.from', $from)
            ->assertJsonPath('data.to', $to)
            ->json('data');

        // Antes del período, la factura a crédito; en el período, solo el pago; la factura al contado (hoy) queda afuera.
        $this->assertSame($credit['totals']['total'], $statement['opening_balance']);
        $this->assertSame(['payment'], collect($statement['movements'])->pluck('type')->all());
        $this->assertSame(bcsub($credit['totals']['total'], '40000', 2), $statement['closing_balance']);

        // El resumen y las facturas pendientes son a hoy, no al final del período.
        $this->assertSame(
            bcadd(Invoice::findOrFail($cash['id'])->balance(), Invoice::findOrFail($credit['id'])->balance(), 2),
            $statement['summary']['balance']
        );
        $this->assertCount(2, $statement['pending_invoices']);
    }

    public function test_the_period_and_format_are_validated(): void
    {
        $this->actingAsAdmin();
        $client = Client::create(['document_number' => 'QA-STMT', 'first_name' => 'Sin', 'last_name' => 'Deuda', 'phone' => '0981000000', 'email' => 'qa-stmt@example.com']);

        $this->getJson("/api/clients/{$client->id}/statement?date_from=2026-12-10&date_to=2026-12-01")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonPath('errors.date_to.0', 'La fecha hasta debe ser igual o posterior a la fecha desde.');
        $this->getJson("/api/clients/{$client->id}/statement?date_from=10/12/2026")->assertStatus(422)->assertJsonValidationErrors(['date_from']);
        $this->getJson("/api/clients/{$client->id}/statement?format=xlsx")->assertStatus(422)->assertJsonValidationErrors(['format']);
        $this->getJson('/api/clients/999999/statement')->assertNotFound()->assertJsonPath('error_code', 'RESOURCE_NOT_FOUND');

        // Un cliente sin documentos: todo en cero, sin facturas pendientes.
        $this->getJson("/api/clients/{$client->id}/statement")
            ->assertOk()
            ->assertJsonPath('data.movements', [])
            ->assertJsonPath('data.pending_invoices', [])
            ->assertJsonPath('data.closing_balance', '0.00')
            ->assertJsonPath('data.summary.balance', '0.00')
            ->assertJsonPath('data.summary.oldest_due_date', null);
    }

    public function test_the_statement_exports_to_csv_and_pdf(): void
    {
        $this->actingAsAdmin();
        [$clientId, , $credit] = $this->clientWithDebt();
        $from = now()->subDays(90)->toDateString();
        $to = now()->toDateString();

        $csv = $this->get("/api/clients/{$clientId}/statement?format=csv&date_from={$from}&date_to={$to}")
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition', "attachment; filename=\"estado-de-cuenta-cliente-{$clientId}_{$from}_{$to}.csv\"")
            ->getContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('"Estado de cuenta"', $csv);
        $this->assertStringContainsString("Período;\"{$from} a {$to}\"", $csv);
        $this->assertStringContainsString('Fecha;Documento;Factura;Descripción;Debe;Haber;Saldo', $csv);
        $this->assertStringContainsString('"Saldo anterior";;;0,00', $csv);
        $this->assertStringContainsString("\"Factura {$credit['number']}\"", $csv);
        $this->assertStringContainsString('Factura;Emisión;Condición;Vencimiento;"Días de atraso"', $csv);

        $pdf = $this->get("/api/clients/{$clientId}/statement?format=pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', "attachment; filename=\"estado-de-cuenta-cliente-{$clientId}.pdf\"")
            ->getContent();

        $this->assertStringStartsWith('%PDF', $pdf);
    }

    /**
     * R-5, docs/diseno-r5.md, sección 4: el estado de cuenta no se recorta. Con más de 250 filas entre movimientos y
     * pendientes, el PDF se rechaza con un mensaje que dice qué hacer; la pantalla y el CSV no tienen límite.
     */
    public function test_the_pdf_is_rejected_with_more_than_250_rows(): void
    {
        $this->actingAsAdmin();
        [$clientId, , $credit] = $this->clientWithDebt();
        // Dos facturas y un cobro (3 movimientos) y 2 pendientes: con 245 cobros más son 250 filas.
        $this->repeatPayment($credit['id'], 245);
        $this->getJson("/api/clients/{$clientId}/statement")->assertOk()->assertJsonCount(248, 'data.movements')->assertJsonCount(2, 'data.pending_invoices');
        $this->get("/api/clients/{$clientId}/statement?format=pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->repeatPayment($credit['id'], 1);
        $message = 'El estado de cuenta tiene 251 filas y el PDF admite hasta 250. Elija un período más corto o descargue el CSV.';
        $this->get("/api/clients/{$clientId}/statement?format=pdf")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonPath('message', $message)
            ->assertJsonPath('errors.format', [$message]);
        $this->get("/api/clients/{$clientId}/statement?format=csv")->assertOk();
        $this->getJson("/api/clients/{$clientId}/statement")->assertOk()->assertJsonCount(249, 'data.movements');

        // Con un período más corto, sí: los cobros son de hace 40 días.
        $this->get("/api/clients/{$clientId}/statement?format=pdf&date_from=".now()->subDays(5)->toDateString())->assertOk();
    }

    /** Cobros de 1 guaraní iguales al primero de la factura, cargados directo. */
    private function repeatPayment(int $invoiceId, int $times): void
    {
        $payment = collect((array) DB::table('payments')->where('invoice_id', $invoiceId)->orderBy('id')->first())->except('id')->all();
        DB::table('payments')->insert(array_map(fn () => [...$payment, 'receipt_number' => 'R5-'.($n = self::uniqueDigits()), 'receipt_sequence' => 900000 + (int) $n, 'amount' => 1], range(1, $times)));
    }

    public function test_only_the_administrator_and_the_cashier_see_the_statement(): void
    {
        $client = Client::create(['document_number' => 'QA-STMT-2', 'first_name' => 'Con', 'last_name' => 'Permiso', 'phone' => '0981000000', 'email' => 'qa-stmt-2@example.com']);

        $this->actingAsRole('cajero');
        $this->getJson("/api/clients/{$client->id}/statement")->assertOk();
        $this->get("/api/clients/{$client->id}/statement?format=pdf")->assertOk();

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson("/api/clients/{$client->id}/statement")->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
            $this->getJson("/api/clients/{$client->id}/statement?format=csv")->assertForbidden();
        }
    }

    /**
     * La migración da el permiso a los roles de un taller ya creado, según la matriz; se revierte y repetirla no
     * duplica nada.
     */
    public function test_the_migration_applies_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000095_add_client_statement_permission.php');
        $has = fn (string $role) => Role::findByName($role, 'api')->fresh()->permissions->pluck('name')->contains('clients.statement');

        $migration->down();
        $this->assertSame(0, Permission::where('name', 'clients.statement')->count());

        $migration->up();
        $migration->up();

        $this->assertSame(1, Permission::where('name', 'clients.statement')->count());
        $this->assertTrue($has('administrador'));
        $this->assertTrue($has('cajero'));

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->assertFalse($has($role), $role);
        }
    }
}
