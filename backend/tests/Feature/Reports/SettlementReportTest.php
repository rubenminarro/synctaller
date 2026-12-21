<?php

namespace Tests\Feature\Reports;

use App\Models\BankAccount;
use App\Models\CardProcessor;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceStamp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Invoices\InvoiceTestCase;

/**
 * Reportes de pendientes, comisiones y diferencias de la acreditación de los cobros (CON-05, historial 2.200, reglas
 * 6.52, docs/diseno-con-05.md). Solo lectura: leen lo que registraron CON-02 a CON-04. Lo anulado no cuenta.
 */
class SettlementReportTest extends InvoiceTestCase
{
    private User $admin;

    private BankAccount $account;

    private BankAccount $otherAccount;

    private CardProcessor $processor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->actingAsAdmin();
        $this->account = BankAccount::create([
            'name' => 'Itaú corriente',
            'bank_name' => 'Banco Itaú',
            'account_type' => 'checking',
            'account_number' => '700-123456',
        ]);
        $this->otherAccount = BankAccount::create([
            'name' => 'Continental ahorro',
            'bank_name' => 'Banco Continental',
            'account_type' => 'savings',
            'account_number' => '100-999',
        ]);
        $this->processor = CardProcessor::create(['name' => 'Bancard']);
    }

    private function issuedInvoice(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $invoice = $this->readyInvoice();

        return $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    }

    /**
     * Cobro registrado; con `$daysAgo`, la fecha del cobro se lleva atrás.
     */
    private function payment(string $method, int $amount, int $daysAgo = 0): array
    {
        $payment = $this->postJson("/api/invoices/{$this->issuedInvoice()['id']}/payments", [
            'amount' => $amount,
            'method' => $method,
            'reference' => 'OP-'.self::uniqueDigits(),
            'bank' => $method === 'check' ? 'Banco Continental' : null,
        ])->assertCreated()->json('data');

        if ($daysAgo > 0) {
            DB::table('payments')->where('id', $payment['id'])->update(['payment_date' => today()->subDays($daysAgo)->toDateString()]);
        }

        return $payment;
    }

    private function confirm(array $payment, array $data = [], ?BankAccount $account = null)
    {
        return $this->postJson("/api/payments/{$payment['id']}/settlement", [
            'bank_account_id' => ($account ?? $this->account)->id,
            'credited_on' => today()->toDateString(),
            'credited_amount' => (int) round((float) $payment['amount']),
            ...$data,
        ]);
    }

    /**
     * Liquidación de tarjeta de un cobro de 110.000: comisión 3.300 (IVA 300), retenciones 1.100 y 1.100, neto 104.500.
     */
    private function cardSettlement(int $creditedAmount = 104500, ?string $documentDate = null)
    {
        $payment = $this->payment('card', 110000);

        $response = $this->postJson('/api/card-settlements', [
            'card_processor_id' => $this->processor->id,
            'bank_account_id' => $this->account->id,
            'document_number' => '001-001-'.self::uniqueDigits(7),
            'stamp_number' => '16543210',
            'document_date' => today()->toDateString(),
            'credited_on' => today()->toDateString(),
            'commission_vat_amount' => 300,
            'credited_amount' => $creditedAmount,
            'difference_reason' => $creditedAmount === 104500 ? null : 'La procesadora descontó un cargo',
            'lines' => [
                ['payment_id' => $payment['id'], 'commission_amount' => 3300, 'vat_withholding_amount' => 1100, 'income_withholding_amount' => 1100],
            ],
        ]);

        if ($documentDate !== null && $response->status() === 201) {
            DB::table('card_settlements')->where('id', $response->json('data.id'))->update(['document_date' => $documentDate]);
        }

        return $response;
    }

    /**
     * Lote de pago de dos facturas a crédito del mismo pagador, sin acreditar.
     */
    private function batch(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $client = null;
        $payments = [];

        for ($i = 0; $i < 2; $i++) {
            $draft = $this->readyInvoice();
            $client ??= Client::findOrFail(Invoice::findOrFail($draft['id'])->client_id);
            DB::table('invoices')->where('id', $draft['id'])->update(['client_id' => $client->id]);
            $this->patchJson("/api/invoices/{$draft['id']}", ['condition' => 'credit', 'due_date' => now()->addDays(30)->toDateString()])->assertOk();
            $invoice = $this->postJson("/api/invoices/{$draft['id']}/issue")->assertOk()->json('data');
            $payments[] = ['invoice_id' => $invoice['id'], 'amount' => (int) round((float) $invoice['totals']['total'])];
        }

        return $this->postJson('/api/payment-batches', [
            'client_id' => $client->id,
            'method' => 'transfer',
            'batch_date' => today()->toDateString(),
            'reference' => 'TRF-'.self::uniqueDigits(),
            'bank' => 'Banco Continental',
            'transfer_amount' => array_sum(array_column($payments, 'amount')),
            'payments' => $payments,
        ])->assertCreated()->json('data');
    }

    private function settleBatch(array $batch, array $data = [])
    {
        return $this->postJson("/api/payment-batches/{$batch['id']}/settlement", [
            'bank_account_id' => $this->account->id,
            'credited_on' => today()->toDateString(),
            'credited_amount' => (int) round((float) $batch['transfer_amount']),
            ...$data,
        ]);
    }

    public function test_pending_lists_the_five_blocks_with_age_and_leaves_out_what_is_resolved(): void
    {
        $oldTransfer = $this->payment('transfer', 100000, 40);
        $check = $this->payment('check', 200000, 10);
        $card = $this->payment('card', 50000, 3);
        $this->payment('cash', 70000);
        $cancelled = $this->payment('transfer', 10000);
        $this->postJson("/api/payments/{$cancelled['id']}/cancel", ['reason' => 'Mal cargado'])->assertOk();
        $batch = $this->batch();

        // Rechazado y todavía no anulado: aparece "a anular" y deja de estar sin acreditar.
        $rejected = $this->payment('check', 30000);
        $this->postJson("/api/payments/{$rejected['id']}/settlement/reject", ['reason' => 'Cheque sin fondos'])->assertCreated();

        // Acreditado y sin conciliar, en cada cuenta.
        $settled = $this->payment('transfer', 80000);
        $this->confirm($settled)->assertCreated();
        $other = $this->payment('transfer', 60000);
        $this->confirm($other, [], $this->otherAccount)->assertCreated();

        // Una conciliación abierta con una partida sin registro; una anulada no cuenta.
        $reconciliation = $this->postJson('/api/bank-reconciliations', [
            'bank_account_id' => $this->account->id,
            'period_start' => today()->startOfMonth()->toDateString(),
            'period_end' => today()->toDateString(),
        ])->assertCreated()->json('data');
        $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/unregistered-lines", [
            'statement_date' => today()->toDateString(),
            'amount' => 350000,
            'description' => 'Crédito sin identificar',
        ])->assertCreated();

        $report = $this->getJson('/api/reports/settlements/pending')->assertOk()->json('data');

        $this->assertSame(today()->toDateString(), $report['as_of']);
        $transferAmount = (int) round((float) $batch['transfer_amount']);
        $this->assertSame(4, $report['totals']['unsettled_count']);
        $this->assertSame(number_format(350000 + $transferAmount, 2, '.', ''), $report['totals']['unsettled_amount']);
        $this->assertEqualsCanonicalizing(
            ["payment:{$oldTransfer['id']}", "payment:{$check['id']}", "payment:{$card['id']}", "payment_batch:{$batch['id']}"],
            collect($report['unsettled'])->map(fn (array $row) => "{$row['type']}:{$row['id']}")->all()
        );
        $this->assertSame(40, collect($report['unsettled'])->firstWhere('id', $oldTransfer['id'])['pending_days']);
        $this->assertSame(2, collect($report['unsettled'])->firstWhere('type', 'payment_batch')['invoices_count']);

        $ages = collect($report['unsettled_by_age'])->keyBy('age');
        $this->assertSame(2, $ages['days_0_7']['count']); // tarjeta y lote
        $this->assertSame(1, $ages['days_8_15']['count']);
        $this->assertSame(0, $ages['days_16_30']['count']);
        $this->assertSame('100000.00', $ages['days_over_30']['amount']);
        $this->assertSame(['card', 'check', 'transfer'], collect($report['unsettled_by_method'])->pluck('method')->all());

        $this->assertSame(1, $report['totals']['rejected_count']);
        $this->assertSame('30000.00', $report['rejected'][0]['amount']);
        $this->assertSame('Cheque sin fondos', $report['rejected'][0]['rejection_reason']);
        $this->assertSame($this->admin->name, $report['rejected'][0]['rejected_by']);

        $this->assertSame(2, $report['totals']['unreconciled_count']);
        $this->assertSame('140000.00', $report['totals']['unreconciled_amount']);
        $this->assertEqualsCanonicalizing(['Itaú corriente', 'Continental ahorro'], collect($report['unreconciled_by_account'])->pluck('bank_account_name')->all());

        $this->assertSame(1, $report['totals']['unregistered_count']);
        $this->assertSame('350000.00', $report['unregistered_lines'][0]['amount']);
        $this->assertSame('open', $report['unregistered_lines'][0]['reconciliation_status']);

        // Filtros: el medio y la cuenta.
        $byMethod = $this->getJson('/api/reports/settlements/pending?method=check')->assertOk()->json('data');
        $this->assertSame([$check['id']], collect($byMethod['unsettled'])->pluck('id')->all());
        $this->assertSame(1, $byMethod['totals']['rejected_count']);
        $byAccount = $this->getJson("/api/reports/settlements/pending?bank_account_id={$this->otherAccount->id}")->assertOk()->json('data');
        $this->assertSame('60000.00', $byAccount['totals']['unreconciled_amount']);
        $this->assertSame(0, $byAccount['totals']['unregistered_count']);

        // Resuelto, sale: anular el cobro rechazado, conciliar lo acreditado y acreditar el lote.
        $this->postJson("/api/payments/{$rejected['id']}/cancel", ['reason' => 'El cheque no tenía fondos'])->assertOk();
        $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/items", ['movements' => [
            ['type' => 'payment_settlement', 'id' => $this->getJson("/api/payments/{$settled['id']}")->json('data.settlement.id')],
        ]])->assertOk();
        $this->settleBatch($batch)->assertCreated();

        $after = $this->getJson('/api/reports/settlements/pending')->assertOk()->json('data');
        $this->assertSame(3, $after['totals']['unsettled_count']);
        $this->assertSame(0, $after['totals']['rejected_count']);
        $this->assertSame(2, $after['totals']['unreconciled_count']); // el lote acreditado entra, la transferencia conciliada sale
        $this->assertNotContains('payment_settlement:'.$this->getJson("/api/payments/{$settled['id']}")->json('data.settlement.id'),
            collect($after['unreconciled'])->map(fn (array $row) => "{$row['type']}:{$row['id']}")->all());
    }

    public function test_pending_shows_what_awaits_approval(): void
    {
        $this->actingAsAdmin();
        Sanctum::actingAs($this->admin);
        $this->patchJson('/api/operation-policies/settlement_difference', ['mode' => 'second_user', 'min_amount' => 1000])->assertOk();

        $transfer = $this->payment('transfer', 100000);
        $this->confirm($transfer, ['credited_amount' => 90000, 'difference_reason' => 'Faltan 10.000'])->assertStatus(202);
        $this->cardSettlement(100000)->assertStatus(202);

        $report = $this->getJson('/api/reports/settlements/pending')->assertOk()->json('data');

        $this->assertSame(2, $report['totals']['awaiting_approval_count']);
        $this->assertSame('190000.00', $report['totals']['awaiting_approval_amount']);
        $this->assertEqualsCanonicalizing(['payment_settlement', 'card_settlement'], collect($report['awaiting_approval'])->pluck('type')->all());
        $this->assertSame('-10000.00', collect($report['awaiting_approval'])->firstWhere('type', 'payment_settlement')['difference_amount']);
        $this->assertSame($this->admin->name, $report['awaiting_approval'][0]['requested_by']);
        // En aprobación no está sin acreditar ni sin conciliar.
        $this->assertSame(0, $report['totals']['unsettled_count']);
        $this->assertSame(0, $report['totals']['unreconciled_count']);

        $onlyTransfers = $this->getJson('/api/reports/settlements/pending?method=transfer')->assertOk()->json('data');
        $this->assertSame(['payment_settlement'], collect($onlyTransfers['awaiting_approval'])->pluck('type')->all());
    }

    public function test_fees_by_document_date_with_processor_subtotals_and_bank_charges(): void
    {
        $november = today()->subMonthNoOverflow()->startOfMonth();
        $inPeriod = $this->cardSettlement(104500, $november->copy()->addDays(9)->toDateString())->assertCreated()->json('data');
        $this->cardSettlement(104500, $november->copy()->addDays(19)->toDateString())->assertCreated();
        // Fuera del período (documento de este mes) y anulada: no cuentan.
        $this->cardSettlement()->assertCreated();
        $cancelled = $this->cardSettlement(104500, $november->copy()->addDays(5)->toDateString())->assertCreated()->json('data');
        $this->postJson("/api/card-settlements/{$cancelled['id']}/cancel", ['reason' => 'Mal cargada'])->assertOk();

        // Gastos bancarios por la fecha de acreditación.
        $transfer = $this->payment('transfer', 100000);
        $settlement = $this->confirm($transfer, ['credited_amount' => 97000, 'bank_charges' => 3000])->assertCreated()->json('data');
        DB::table('payment_settlements')->where('id', $settlement['id'])->update(['credited_on' => $november->copy()->addDays(2)->toDateString()]);
        $batch = $this->batch();
        $batchSettlement = $this->settleBatch($batch, ['credited_amount' => (int) round((float) $batch['transfer_amount']) - 5000, 'bank_charges' => 5000])
            ->assertCreated()->json('data');
        DB::table('payment_batch_settlements')->where('id', $batchSettlement['id'])->update(['credited_on' => $november->copy()->addDays(3)->toDateString()]);

        $query = 'date_from='.$november->toDateString().'&date_to='.$november->copy()->endOfMonth()->toDateString();
        $report = $this->getJson("/api/reports/settlements/fees?{$query}")->assertOk()->json('data');

        $this->assertSame(2, $report['totals']['card_settlements_count']);
        $this->assertSame('220000.00', $report['totals']['gross_amount']);
        $this->assertSame('6600.00', $report['totals']['commission_amount']);
        $this->assertSame('600.00', $report['totals']['commission_vat_amount']);
        $this->assertSame('2200.00', $report['totals']['vat_withholding_amount']);
        $this->assertSame('2200.00', $report['totals']['income_withholding_amount']);
        $this->assertSame('8000.00', $report['totals']['bank_charges']);
        $this->assertSame(2, $report['totals']['bank_charges_count']);

        $this->assertSame('Bancard', $report['by_processor'][0]['processor_name']);
        $this->assertSame('209000.00', $report['by_processor'][0]['expected_net_amount']);
        $row = collect($report['card_settlements'])->firstWhere('card_settlement_id', $inPeriod['id']);
        $this->assertSame(1, $row['payments_count']);
        $this->assertSame('16543210', $row['stamp_number']);
        $this->assertSame('104500.00', $row['credited_amount']);
        $this->assertSame([['bank_account_name' => 'Itaú corriente', 'settlements_count' => 2, 'bank_charges' => '8000.00']], $report['bank_charges_by_account']);

        $otherProcessor = CardProcessor::create(['name' => 'Pagopar']);
        $filtered = $this->getJson("/api/reports/settlements/fees?{$query}&card_processor_id={$otherProcessor->id}&bank_account_id={$this->otherAccount->id}")
            ->assertOk()->json('data');
        $this->assertSame(0, $filtered['totals']['card_settlements_count']);
        $this->assertSame('0.00', $filtered['totals']['bank_charges']);
    }

    public function test_differences_with_sign_type_totals_and_who_approved(): void
    {
        $approver = $this->actingAsAdmin();
        Sanctum::actingAs($this->admin);

        // Sin política: de menos (transferencia) y de más (lote); la tarjeta con diferencia, una vez y no por línea.
        $short = $this->payment('transfer', 100000);
        $this->confirm($short, ['credited_amount' => 95000, 'bank_charges' => 0, 'difference_reason' => 'La aseguradora descontó una tasa'])->assertCreated();
        $exact = $this->payment('transfer', 50000);
        $this->confirm($exact)->assertCreated();
        $batch = $this->batch();
        $this->settleBatch($batch, ['credited_amount' => (int) round((float) $batch['transfer_amount']) + 2000, 'difference_reason' => 'Pagó de más'])->assertCreated();
        $this->cardSettlement(104000)->assertCreated();

        // Con política: una aprobada y una en aprobación.
        $this->patchJson('/api/operation-policies/settlement_difference', ['mode' => 'second_user', 'min_amount' => 1000])->assertOk();
        $approved = $this->payment('check', 40000);
        $approval = $this->confirm($approved, ['credited_amount' => 37000, 'difference_reason' => 'Gasto del canje'])->assertStatus(202)->json('data');
        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$approval['id']}/approve")->assertOk();
        Sanctum::actingAs($this->admin);
        $waiting = $this->payment('transfer', 30000);
        $this->confirm($waiting, ['credited_amount' => 31500, 'difference_reason' => 'Intereses'])->assertStatus(202);

        $report = $this->getJson('/api/reports/settlements/differences')->assertOk()->json('data');

        $this->assertSame(5, $report['totals']['differences_count']);
        $this->assertSame(2, $report['totals']['positive_count']);
        $this->assertSame('3500.00', $report['totals']['positive_amount']);
        $this->assertSame(3, $report['totals']['negative_count']);
        $this->assertSame('-8500.00', $report['totals']['negative_amount']);
        $this->assertSame('-5000.00', $report['totals']['net_amount']);
        $this->assertSame(['payment_settlement', 'card_settlement', 'payment_batch_settlement'], collect($report['by_type'])->pluck('type')->all());
        $this->assertSame(1, collect($report['differences'])->where('type', 'card_settlement')->count());

        $rows = collect($report['differences'])->keyBy('difference_reason');
        $this->assertSame('100000.00', $rows['La aseguradora descontó una tasa']['expected_amount']);
        $this->assertSame('-5000.00', $rows['La aseguradora descontó una tasa']['difference_amount']);
        $this->assertNull($rows['La aseguradora descontó una tasa']['approved_by']);
        $this->assertSame($this->admin->name, $rows['Gasto del canje']['requested_by']);
        $this->assertSame($approver->name, $rows['Gasto del canje']['approved_by']);
        $this->assertSame('awaiting_approval', $rows['Intereses']['status']);
        $this->assertNull($rows['Intereses']['approved_by']);
        $this->assertSame('104500.00', $rows['La procesadora descontó un cargo']['expected_amount']);

        $negative = $this->getJson('/api/reports/settlements/differences?sign=negative')->assertOk()->json('data');
        $this->assertSame(3, $negative['totals']['differences_count']);
        $this->assertSame('0.00', $negative['totals']['positive_amount']);

        $outside = $this->getJson('/api/reports/settlements/differences?date_from=2020-01-01&date_to=2020-01-31')->assertOk()->json('data');
        $this->assertSame(0, $outside['totals']['differences_count']);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->getJson('/api/reports/settlements/pending?method=cash')->assertUnprocessable()->assertJsonValidationErrors(['method']);
        $this->getJson('/api/reports/settlements/differences?sign=zero')->assertUnprocessable()->assertJsonValidationErrors(['sign']);
        $this->getJson('/api/reports/settlements/fees?bank_account_id=x')->assertUnprocessable()->assertJsonValidationErrors(['bank_account_id']);
    }

    public function test_the_three_reports_download_as_csv_and_pdf(): void
    {
        $this->payment('transfer', 100000);
        $this->cardSettlement(104000)->assertCreated();

        foreach (['pending', 'fees', 'differences'] as $report) {
            $csv = $this->get("/api/reports/settlements/{$report}?format=csv")->assertOk();
            $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
            $this->get("/api/reports/settlements/{$report}?format=pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }

        $content = $this->get('/api/reports/settlements/pending?format=csv')->getContent();
        $this->assertStringContainsString('Sin acreditar por antigüedad', $content);
        $this->assertStringContainsString('Hasta 7 días', $content);
    }

    public function test_permissions_by_role(): void
    {
        foreach (['administrador', 'cajero'] as $role) {
            $this->actingAsRole($role);

            foreach (['pending', 'fees', 'differences'] as $report) {
                $this->getJson("/api/reports/settlements/{$report}")->assertOk();
            }
        }

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);

            foreach (['pending', 'fees', 'differences'] as $report) {
                $this->getJson("/api/reports/settlements/{$report}")->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
            }
        }
    }

    /**
     * La migración da el permiso al administrador y al cajero de un taller ya creado; se revierte y repetirla no
     * duplica nada.
     */
    public function test_the_migration_applies_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000114_add_settlement_report_permission.php');
        $has = fn (string $role) => Role::findByName($role, 'api')->fresh()->permissions->contains('name', 'reports.settlements');

        $migration->down();
        $this->assertSame(0, Permission::where('name', 'reports.settlements')->count());

        $migration->up();
        $migration->up();

        $this->assertSame(1, Permission::where('name', 'reports.settlements')->count());
        $this->assertTrue($has('administrador'));
        $this->assertTrue($has('cajero'));

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->assertFalse($has($role), $role);
        }
    }
}
