<?php

namespace Tests\Feature\PaymentSettlements;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\CardProcessor;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceStamp;
use App\Models\PaymentSettlement;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Invoices\InvoiceTestCase;

/**
 * Conciliación manual contra el extracto (CON-04, historial 2.198, reglas 6.51, docs/diseno-con-04.md): se marcan las
 * acreditaciones sueltas, las liquidaciones de tarjeta y las acreditaciones de lote que el extracto muestra, se anotan
 * los créditos que el sistema no tiene y se cierra. Nunca cambia cobros, acreditaciones ni saldos.
 */
class BankReconciliationTest extends InvoiceTestCase
{
    private User $admin;

    private BankAccount $account;

    private BankAccount $otherAccount;

    private CardProcessor $processor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('tenant_private');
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

    private function payment(array $invoice, string $method, int $amount): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/payments", [
            'amount' => $amount,
            'method' => $method,
            'reference' => 'OP-'.self::uniqueDigits(),
            'bank' => $method === 'check' ? 'Banco Continental' : null,
        ])->assertCreated()->json('data');
    }

    /**
     * Acreditación suelta confirmada de un cobro por transferencia o cheque, con la fecha de acreditación pedida.
     */
    private function standalone(string $method = 'transfer', int $amount = 100000, ?string $creditedOn = null, ?BankAccount $account = null): array
    {
        $payment = $this->payment($this->issuedInvoice(), $method, $amount);
        $settlement = $this->postJson("/api/payments/{$payment['id']}/settlement", [
            'bank_account_id' => ($account ?? $this->account)->id,
            'credited_on' => today()->toDateString(),
            'credited_amount' => $amount,
        ])->assertCreated()->json('data');

        return $this->dated('payment_settlements', $settlement, $creditedOn);
    }

    /**
     * Liquidación de tarjeta registrada de un cobro de 110.000: neto 104.500.
     */
    private function cardSettlement(?string $creditedOn = null): array
    {
        $payment = $this->payment($this->issuedInvoice(), 'card', 110000);
        $settlement = $this->postJson('/api/card-settlements', [
            'card_processor_id' => $this->processor->id,
            'bank_account_id' => $this->account->id,
            'document_number' => '001-001-'.self::uniqueDigits(7),
            'stamp_number' => '16543210',
            'document_date' => today()->toDateString(),
            'credited_on' => today()->toDateString(),
            'commission_vat_amount' => 300,
            'credited_amount' => 104500,
            'lines' => [
                ['payment_id' => $payment['id'], 'commission_amount' => 3300, 'vat_withholding_amount' => 1100, 'income_withholding_amount' => 1100],
            ],
        ])->assertCreated()->json('data');

        return $this->dated('card_settlements', $settlement, $creditedOn);
    }

    /**
     * Acreditación confirmada de un lote de pago de dos facturas a crédito del mismo pagador.
     */
    private function batchSettlement(?string $creditedOn = null): array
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

        $amount = array_sum(array_column($payments, 'amount'));
        $batch = $this->postJson('/api/payment-batches', [
            'client_id' => $client->id,
            'method' => 'transfer',
            'batch_date' => today()->toDateString(),
            'reference' => 'TRF-'.self::uniqueDigits(),
            'bank' => 'Banco Continental',
            'transfer_amount' => $amount,
            'payments' => $payments,
        ])->assertCreated()->json('data');
        $settlement = $this->postJson("/api/payment-batches/{$batch['id']}/settlement", [
            'bank_account_id' => $this->account->id,
            'credited_on' => today()->toDateString(),
            'credited_amount' => $amount,
        ])->assertCreated()->json('data');

        return $this->dated('payment_batch_settlements', $settlement, $creditedOn);
    }

    private function dated(string $table, array $settlement, ?string $creditedOn): array
    {
        if ($creditedOn !== null) {
            DB::table($table)->where('id', $settlement['id'])->update(['credited_on' => $creditedOn]);
            $settlement['credited_on'] = $creditedOn;
        }

        return $settlement;
    }

    private function open(string $start = '2026-11-01', string $end = '2026-11-30', ?BankAccount $account = null)
    {
        return $this->postJson('/api/bank-reconciliations', [
            'bank_account_id' => ($account ?? $this->account)->id,
            'period_start' => $start,
            'period_end' => $end,
            'statement_reference' => 'Extracto 11/2026',
        ]);
    }

    private function mark(array $reconciliation, array $movements)
    {
        return $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/items", ['movements' => $movements]);
    }

    private function cancelReconciliation(array $reconciliation)
    {
        return $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/cancel", ['reason' => 'Se hizo con el extracto equivocado']);
    }

    private function pdf(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'brdoc');
        file_put_contents($path, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << >>\n%%EOF\n");

        return new UploadedFile($path, 'extracto.pdf', null, null, true);
    }

    /**
     * El ejemplo del diseño (sección 3), a escala: una transferencia, una liquidación y un lote de noviembre, y un
     * cheque de octubre sin conciliar que el extracto muestra el 2 de noviembre, más un crédito sin identificar.
     */
    public function test_the_design_example_reconciles_the_three_kinds_and_carries_over_the_previous_check(): void
    {
        $transfer = $this->standalone('transfer', 120000, '2026-11-05');
        $card = $this->cardSettlement('2026-11-12');
        $batch = $this->batchSettlement('2026-11-20');
        $check = $this->standalone('check', 80000, '2026-10-28');
        $balancesBefore = Invoice::orderBy('id')->get()->map(fn (Invoice $invoice) => $invoice->payments()->sum('amount'))->all();
        $settlementsBefore = PaymentSettlement::orderBy('id')->get(['id', 'status', 'credited_amount', 'credited_on'])->toArray();

        $reconciliation = $this->open()->assertCreated()
            ->assertJsonPath('data.status.value', 'open')
            ->assertJsonPath('data.totals.reconciled_amount', '0.00')
            ->json('data');
        $expectedTotal = 120000 + 104500 + (int) $batch['credited_amount'] + 80000;
        $this->assertSame(number_format($expectedTotal, 2, '.', ''), $reconciliation['totals']['unreconciled_amount']);
        $this->assertSame(4, $reconciliation['totals']['unreconciled_count']);

        $movements = $this->getJson("/api/bank-reconciliations/{$reconciliation['id']}/movements")->assertOk()->json('data');
        $this->assertSame(['payment_settlement', 'payment_settlement', 'card_settlement', 'payment_batch_settlement'], array_column($movements, 'type'));
        $this->assertSame([true, false, false, false], array_column($movements, 'is_carried_over'));
        $this->assertSame(['Cheque', 'Transferencia', 'Liquidación de tarjeta', 'Lote de pago'], array_column($movements, 'type_label'));
        $this->assertSame('Bancard', $movements[2]['payer']);

        $detail = $this->mark($reconciliation, [
            ['type' => 'payment_settlement', 'id' => $transfer['id']],
            ['type' => 'card_settlement', 'id' => $card['id']],
            ['type' => 'payment_batch_settlement', 'id' => $batch['id']],
            ['type' => 'payment_settlement', 'id' => $check['id'], 'statement_date' => '2026-11-02'],
        ])->assertOk()->json('data');
        $this->assertCount(4, $detail['items']);
        $this->assertSame('2026-11-02', collect($detail['items'])->firstWhere('movement.id', $check['id'])['statement_date']);
        $this->assertTrue(collect($detail['items'])->firstWhere('movement.id', $check['id'])['is_carried_over']);

        $detail = $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/unregistered-lines", [
            'statement_date' => '2026-11-25',
            'amount' => 350000,
            'description' => 'Crédito sin identificar',
        ])->assertCreated()->json('data');

        $this->assertSame(number_format($expectedTotal, 2, '.', ''), $detail['totals']['reconciled_amount']);
        $this->assertSame(4, $detail['totals']['reconciled_count']);
        $this->assertSame('0.00', $detail['totals']['unreconciled_amount']);
        $this->assertSame('350000.00', $detail['totals']['unregistered_amount']);
        $this->assertSame(number_format($expectedTotal + 350000, 2, '.', ''), $detail['totals']['statement_credits_total']);

        $closed = $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/close")->assertOk()
            ->assertJsonPath('data.status.value', 'closed')
            ->json('data');
        $this->assertSame($detail['totals'], $closed['totals']);
        $this->assertSame($this->admin->id, $closed['closed_by']['id']);
        $stored = BankReconciliation::findOrFail($reconciliation['id']);
        $this->assertSame(number_format($expectedTotal, 2, '.', ''), $stored->reconciled_amount);
        $this->assertNull($stored->open_bank_account_id);

        // Nada cambió en los cobros ni en las acreditaciones.
        $this->assertSame($balancesBefore, Invoice::orderBy('id')->get()->map(fn (Invoice $invoice) => $invoice->payments()->sum('amount'))->all());
        $this->assertSame($settlementsBefore, PaymentSettlement::orderBy('id')->get(['id', 'status', 'credited_amount', 'credited_on'])->toArray());

        // Cada acreditación muestra la conciliación que la marcó.
        $this->getJson("/api/payment-settlements/{$transfer['id']}")->assertOk()
            ->assertJsonPath('data.reconciliation.id', $reconciliation['id'])
            ->assertJsonPath('data.reconciliation.status.value', 'closed');
        $this->getJson("/api/card-settlements/{$card['id']}")->assertOk()->assertJsonPath('data.reconciliation.id', $reconciliation['id']);
        $this->getJson("/api/payment-batches/{$batch['payment_batch']['id']}")->assertOk()
            ->assertJsonPath('data.settlement_detail.reconciliation.id', $reconciliation['id']);

        $this->getJson('/api/bank-reconciliations?bank_account_id='.$this->account->id)->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.0.totals.reconciled_count', 4);
    }

    public function test_one_open_per_account_and_no_overlapping_periods(): void
    {
        $first = $this->open()->assertCreated()->json('data');

        $this->open('2026-12-01', '2026-12-31')->assertStatus(409)->assertJsonPath('error_code', 'BANK_RECONCILIATION_OPEN_EXISTS');
        // Otra cuenta, aunque esté inactiva (regla 11), puede abrir la suya.
        $this->otherAccount->update(['is_active' => false]);
        $this->open(account: $this->otherAccount)->assertCreated();

        $this->postJson("/api/bank-reconciliations/{$first['id']}/close")->assertOk();
        $this->open('2026-11-20', '2026-12-10')->assertStatus(409)->assertJsonPath('error_code', 'BANK_RECONCILIATION_PERIOD_OVERLAP');
        $second = $this->open('2026-12-01', '2026-12-31')->assertCreated()->json('data');

        // El período no se puede mover encima de otro.
        $this->patchJson("/api/bank-reconciliations/{$second['id']}", ['period_start' => '2026-11-30'])
            ->assertStatus(409)->assertJsonPath('error_code', 'BANK_RECONCILIATION_PERIOD_OVERLAP');

        // Una anulada no cuenta.
        $this->cancelReconciliation($first)->assertOk();
        $this->patchJson("/api/bank-reconciliations/{$second['id']}", ['period_start' => '2026-11-15', 'notes' => 'Desde mediados de noviembre'])
            ->assertOk()
            ->assertJsonPath('data.period_start', '2026-11-15')
            ->assertJsonPath('data.notes', 'Desde mediados de noviembre');

        $this->postJson('/api/bank-reconciliations', ['bank_account_id' => $this->account->id, 'period_start' => '2026-12-31', 'period_end' => '2026-12-01'])
            ->assertUnprocessable()->assertJsonStructure(['errors' => ['period_end']]);
    }

    public function test_only_current_movements_of_the_account_up_to_the_period_end_can_be_marked(): void
    {
        $reconciliation = $this->open()->assertCreated()->json('data');
        $later = $this->standalone('transfer', 100000, '2026-12-01');
        $otherAccount = $this->standalone('transfer', 100000, '2026-11-10', $this->otherAccount);
        $cancelled = $this->standalone('transfer', 100000, '2026-11-10');
        $this->postJson("/api/payment-settlements/{$cancelled['id']}/cancel", ['reason' => 'Mal cargada'])->assertOk();
        $rejectedPayment = $this->payment($this->issuedInvoice(), 'transfer', 50000);
        $rejected = $this->postJson("/api/payments/{$rejectedPayment['id']}/settlement/reject", ['reason' => 'No llegó'])->assertCreated()->json('data');
        $card = $this->cardSettlement('2026-11-12');
        $cardLine = PaymentSettlement::where('card_settlement_id', $card['id'])->firstOrFail();

        foreach ([
            ['type' => 'payment_settlement', 'id' => $later['id']],
            ['type' => 'payment_settlement', 'id' => $otherAccount['id']],
            ['type' => 'payment_settlement', 'id' => $cancelled['id']],
            ['type' => 'payment_settlement', 'id' => $rejected['id']],
            // La línea de una liquidación es su detalle, no un movimiento aparte.
            ['type' => 'payment_settlement', 'id' => $cardLine->id],
            ['type' => 'card_settlement', 'id' => 999999],
        ] as $movement) {
            $this->mark($reconciliation, [$movement])->assertUnprocessable()->assertJsonPath('error_code', 'MOVEMENT_NOT_RECONCILABLE');
        }

        $this->assertSame(['card_settlement'], array_column(
            $this->getJson("/api/bank-reconciliations/{$reconciliation['id']}/movements")->assertOk()->json('data'),
            'type'
        ));
        $this->assertSame(0, BankReconciliationItem::count());
    }

    public function test_a_movement_is_in_a_single_current_reconciliation(): void
    {
        $transfer = $this->standalone('transfer', 100000, '2026-11-05');
        $november = $this->open()->assertCreated()->json('data');
        $other = $this->open('2026-11-01', '2026-11-30', $this->otherAccount)->assertCreated()->json('data');

        $this->mark($november, [['type' => 'payment_settlement', 'id' => $transfer['id']]])->assertOk();
        $this->mark($november, [['type' => 'payment_settlement', 'id' => $transfer['id']]])
            ->assertStatus(409)->assertJsonPath('error_code', 'MOVEMENT_ALREADY_RECONCILED');

        // Cerrada la de noviembre, la de diciembre ya no lo ofrece ni lo acepta.
        $this->postJson("/api/bank-reconciliations/{$november['id']}/close")->assertOk();
        $december = $this->open('2026-12-01', '2026-12-31')->assertCreated()->json('data');
        $this->assertSame([], $this->getJson("/api/bank-reconciliations/{$december['id']}/movements")->assertOk()->json('data'));
        $this->mark($december, [['type' => 'payment_settlement', 'id' => $transfer['id']]])
            ->assertStatus(409)->assertJsonPath('error_code', 'MOVEMENT_ALREADY_RECONCILED');
        $this->mark($other, [['type' => 'payment_settlement', 'id' => $transfer['id']]])
            ->assertUnprocessable()->assertJsonPath('error_code', 'MOVEMENT_NOT_RECONCILABLE');

        // Anulada la de noviembre, el movimiento queda libre: aparece como arrastre en diciembre.
        $this->cancelReconciliation($november)->assertOk()->assertJsonPath('data.status.value', 'cancelled');
        $this->assertNull(BankReconciliationItem::firstOrFail()->open_movement_key);
        $movements = $this->getJson("/api/bank-reconciliations/{$december['id']}/movements")->assertOk()->json('data');
        $this->assertSame([true], array_column($movements, 'is_carried_over'));
        $this->mark($december, [['type' => 'payment_settlement', 'id' => $transfer['id']]])->assertOk()
            ->assertJsonPath('data.totals.reconciled_amount', '100000.00');
    }

    public function test_unmarking_and_the_period_cannot_leave_out_a_marked_movement(): void
    {
        $transfer = $this->standalone('transfer', 100000, '2026-11-20');
        $reconciliation = $this->open()->assertCreated()->json('data');
        $detail = $this->mark($reconciliation, [['type' => 'payment_settlement', 'id' => $transfer['id'], 'statement_date' => '2026-11-20']])
            ->assertOk()->json('data');
        // La misma fecha que la acreditación no se anota.
        $this->assertNull($detail['items'][0]['statement_date']);

        $this->patchJson("/api/bank-reconciliations/{$reconciliation['id']}", ['period_end' => '2026-11-15'])
            ->assertUnprocessable()->assertJsonStructure(['errors' => ['period_end']]);

        $detail = $this->deleteJson("/api/bank-reconciliations/{$reconciliation['id']}/items/{$detail['items'][0]['id']}")->assertOk()->json('data');
        $this->assertSame([], $detail['items']);
        $this->assertSame('100000.00', $detail['totals']['unreconciled_amount']);
        $this->patchJson("/api/bank-reconciliations/{$reconciliation['id']}", ['period_end' => '2026-11-15'])->assertOk();
        $this->assertSame(0, $this->getJson("/api/bank-reconciliations/{$reconciliation['id']}")->json('data.totals.unreconciled_count'));
    }

    public function test_a_closed_or_cancelled_reconciliation_accepts_no_changes(): void
    {
        $transfer = $this->standalone('transfer', 100000, '2026-11-05');
        $reconciliation = $this->open()->assertCreated()->json('data');
        $detail = $this->mark($reconciliation, [['type' => 'payment_settlement', 'id' => $transfer['id']]])->assertOk()->json('data');
        $line = $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/unregistered-lines", [
            'statement_date' => '2026-11-25', 'amount' => 1500, 'description' => 'Intereses',
        ])->assertCreated()->json('data.unregistered_lines.0');
        $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/close")->assertOk();

        $id = $reconciliation['id'];
        $responses = [
            $this->patchJson("/api/bank-reconciliations/{$id}", ['notes' => 'Otra']),
            $this->mark($reconciliation, [['type' => 'payment_settlement', 'id' => $transfer['id']]]),
            $this->deleteJson("/api/bank-reconciliations/{$id}/items/{$detail['items'][0]['id']}"),
            $this->postJson("/api/bank-reconciliations/{$id}/unregistered-lines", ['statement_date' => '2026-11-25', 'amount' => 1, 'description' => 'X']),
            $this->deleteJson("/api/bank-reconciliations/{$id}/unregistered-lines/{$line['id']}"),
            $this->post("/api/bank-reconciliations/{$id}/documents", ['file' => $this->pdf()], ['Accept' => 'application/json']),
            $this->postJson("/api/bank-reconciliations/{$id}/close"),
        ];

        foreach ($responses as $response) {
            $response->assertStatus(409)->assertJsonPath('error_code', 'BANK_RECONCILIATION_NOT_OPEN');
        }

        $this->cancelReconciliation($reconciliation)->assertOk()
            ->assertJsonPath('data.cancellation_reason', 'Se hizo con el extracto equivocado')
            ->assertJsonPath('data.cancelled_by.id', $this->admin->id);
        $this->cancelReconciliation($reconciliation)->assertStatus(409)->assertJsonPath('error_code', 'BANK_RECONCILIATION_NOT_CANCELLABLE');
        $this->postJson("/api/bank-reconciliations/{$id}/close")->assertStatus(409)->assertJsonPath('error_code', 'BANK_RECONCILIATION_NOT_OPEN');
    }

    public function test_cancelling_an_open_reconciliation_keeps_its_totals(): void
    {
        $transfer = $this->standalone('transfer', 100000, '2026-11-05');
        $this->standalone('check', 40000, '2026-11-10');
        $reconciliation = $this->open()->assertCreated()->json('data');
        $this->mark($reconciliation, [['type' => 'payment_settlement', 'id' => $transfer['id']]])->assertOk();
        $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/unregistered-lines", [
            'statement_date' => '2026-11-25', 'amount' => 1500, 'description' => 'Intereses',
        ])->assertCreated();

        $totals = $this->cancelReconciliation($reconciliation)->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.closed_at', null)
            ->json('data.totals');

        $this->assertSame([
            'reconciled_amount' => '100000.00',
            'reconciled_count' => 1,
            'unreconciled_amount' => '40000.00',
            'unreconciled_count' => 1,
            'unregistered_amount' => '1500.00',
            'statement_credits_total' => '101500.00',
        ], $totals);
    }

    public function test_a_reconciled_movement_is_not_cancelled_until_it_is_released(): void
    {
        $transfer = $this->standalone('transfer', 100000, '2026-11-05');
        $card = $this->cardSettlement('2026-11-12');
        $batch = $this->batchSettlement('2026-11-20');
        $reconciliation = $this->open()->assertCreated()->json('data');
        $detail = $this->mark($reconciliation, [
            ['type' => 'payment_settlement', 'id' => $transfer['id']],
            ['type' => 'card_settlement', 'id' => $card['id']],
            ['type' => 'payment_batch_settlement', 'id' => $batch['id']],
        ])->assertOk()->json('data');

        $cancel = fn (string $path) => $this->postJson($path, ['reason' => 'Mal cargada']);
        $cancel("/api/payment-settlements/{$transfer['id']}/cancel")->assertStatus(409)->assertJsonPath('error_code', 'SETTLEMENT_RECONCILED');
        $cancel("/api/card-settlements/{$card['id']}/cancel")->assertStatus(409)->assertJsonPath('error_code', 'SETTLEMENT_RECONCILED');
        $cancel("/api/payment-batch-settlements/{$batch['id']}/cancel")->assertStatus(409)->assertJsonPath('error_code', 'SETTLEMENT_RECONCILED');

        // Abierta: se desmarca y se anula.
        $item = collect($detail['items'])->firstWhere('movement.type', 'payment_settlement');
        $this->deleteJson("/api/bank-reconciliations/{$reconciliation['id']}/items/{$item['id']}")->assertOk();
        $cancel("/api/payment-settlements/{$transfer['id']}/cancel")->assertOk()->assertJsonPath('data.status.value', 'cancelled');

        // Cerrada: se anula la conciliación.
        $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/close")->assertOk();
        $cancel("/api/card-settlements/{$card['id']}/cancel")->assertStatus(409)->assertJsonPath('error_code', 'SETTLEMENT_RECONCILED');
        $this->cancelReconciliation($reconciliation)->assertOk();
        $cancel("/api/card-settlements/{$card['id']}/cancel")->assertOk();
        $cancel("/api/payment-batch-settlements/{$batch['id']}/cancel")->assertOk();
    }

    public function test_an_account_with_a_reconciliation_is_not_deleted(): void
    {
        $reconciliation = $this->open(account: $this->otherAccount)->assertCreated()->json('data');
        $this->cancelReconciliation($reconciliation)->assertOk();

        $this->deleteJson("/api/bank-accounts/{$this->otherAccount->id}")->assertStatus(409)->assertJsonPath('error_code', 'BANK_ACCOUNT_IN_USE');
    }

    public function test_the_statement_is_attached_and_downloaded(): void
    {
        $reconciliation = $this->open()->assertCreated()->json('data');

        $document = $this->post("/api/bank-reconciliations/{$reconciliation['id']}/documents", ['file' => $this->pdf(), 'notes' => 'Hoja 1'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.original_name', 'extracto.pdf')
            ->assertJsonMissingPath('data.path')
            ->json('data');

        $xml = tempnam(sys_get_temp_dir(), 'brxml');
        file_put_contents($xml, '<?xml version="1.0"?><extracto/>');
        $this->post("/api/bank-reconciliations/{$reconciliation['id']}/documents", ['file' => new UploadedFile($xml, 'extracto.xml', null, null, true)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonStructure(['errors' => ['file']]);

        $this->getJson("/api/bank-reconciliations/{$reconciliation['id']}")->assertOk()->assertJsonCount(1, 'data.documents');
        $response = $this->get("/api/bank-reconciliations/{$reconciliation['id']}/documents/{$document['id']}");
        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertTrue(AuditLog::where('event', 'downloaded')->where('auditable_type', 'bank_reconciliation_document')->exists());

        // Un adjunto de otra conciliación no se descarga por esta.
        $other = $this->open(account: $this->otherAccount)->assertCreated()->json('data');
        $this->get("/api/bank-reconciliations/{$other['id']}/documents/{$document['id']}", ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_everything_is_audited(): void
    {
        $transfer = $this->standalone('transfer', 100000, '2026-11-05');
        $reconciliation = $this->open()->assertCreated()->json('data');
        $item = $this->mark($reconciliation, [['type' => 'payment_settlement', 'id' => $transfer['id']]])->json('data.items.0');
        $this->deleteJson("/api/bank-reconciliations/{$reconciliation['id']}/items/{$item['id']}")->assertOk();
        $this->mark($reconciliation, [['type' => 'payment_settlement', 'id' => $transfer['id']]])->assertOk();
        $line = $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/unregistered-lines", [
            'statement_date' => '2026-11-25', 'amount' => 1500, 'description' => 'Intereses',
        ])->json('data.unregistered_lines.0');
        $this->deleteJson("/api/bank-reconciliations/{$reconciliation['id']}/unregistered-lines/{$line['id']}")->assertOk();
        $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/close")->assertOk();
        $this->cancelReconciliation($reconciliation)->assertOk();

        $events = fn (string $type) => AuditLog::where('auditable_type', $type)->orderBy('id')->pluck('event')->map(fn ($event) => $event->value ?? $event)->all();
        $this->assertSame(['created', 'updated', 'updated'], $events('bank_reconciliation'));
        $this->assertSame(['created', 'deleted', 'created', 'updated'], $events('bank_reconciliation_item'));
        $this->assertSame(['created', 'deleted'], $events('bank_reconciliation_unregistered_line'));
    }

    public function test_permissions_by_role(): void
    {
        $transfer = $this->standalone('transfer', 100000, '2026-11-05');

        $this->actingAsRole('cajero');
        $reconciliation = $this->open()->assertCreated()->json('data');
        $this->getJson('/api/bank-reconciliations')->assertOk();
        $this->getJson("/api/bank-reconciliations/{$reconciliation['id']}/movements")->assertOk();
        $this->mark($reconciliation, [['type' => 'payment_settlement', 'id' => $transfer['id']]])->assertOk();
        $this->postJson("/api/bank-reconciliations/{$reconciliation['id']}/close")->assertOk();
        $this->cancelReconciliation($reconciliation)->assertForbidden();

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/bank-reconciliations')->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
            $this->getJson("/api/bank-reconciliations/{$reconciliation['id']}")->assertForbidden();
            $this->getJson("/api/bank-reconciliations/{$reconciliation['id']}/movements")->assertForbidden();
            $this->open('2026-12-01', '2026-12-31')->assertForbidden();
            $this->cancelReconciliation($reconciliation)->assertForbidden();
        }

        Sanctum::actingAs($this->admin);
        $this->cancelReconciliation($reconciliation)->assertOk();
    }

    /**
     * La migración da los permisos a los roles de un taller ya creado, según la matriz; se revierte y repetirla no
     * duplica nada.
     */
    public function test_the_migration_applies_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000113_add_bank_reconciliation_permissions.php');
        $role = fn (string $name) => Role::findByName($name, 'api')->fresh()->permissions->pluck('name');
        $all = ['bank-reconciliations.index', 'bank-reconciliations.store', 'bank-reconciliations.cancel'];

        $migration->down();
        $this->assertSame(0, Permission::whereIn('name', $all)->count());

        $migration->up();
        $migration->up();

        $this->assertSame(3, Permission::whereIn('name', $all)->count());
        $this->assertEqualsCanonicalizing($all, $role('administrador')->intersect($all)->values()->all());
        $this->assertEqualsCanonicalizing(['bank-reconciliations.index', 'bank-reconciliations.store'], $role('cajero')->intersect($all)->values()->all());

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $name) {
            $this->assertTrue($role($name)->intersect($all)->isEmpty(), $name);
        }
    }
}
