<?php

namespace Tests\Feature\PaymentSettlements;

use App\Enums\InternalNotificationType;
use App\Exceptions\InvoiceException;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\ClientCredit;
use App\Models\Invoice;
use App\Models\InvoiceStamp;
use App\Models\InvoiceWithholding;
use App\Models\Payment;
use App\Models\PaymentBatch;
use App\Models\PaymentBatchSettlement;
use App\Models\User;
use App\Services\InvoiceWithholdingService;
use App\Services\OperationPolicyService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Invoices\InvoiceTestCase;

/**
 * Lotes de pago (CON-03, historial 2.196, reglas 6.50, docs/diseno-con-03.md): una transferencia o un cheque de un
 * pagador que paga varias de sus facturas, con sus retenciones, imputada entera; se anula entera y se acredita una vez.
 */
class PaymentBatchTest extends InvoiceTestCase
{
    private User $admin;

    private BankAccount $account;

    private Client $payer;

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
    }

    /**
     * Facturas emitidas del mismo pagador (el cliente de la primera), a crédito salvo que se pida al contado.
     *
     * @return list<array<string, mixed>>
     */
    private function invoices(int $count, string $condition = 'credit'): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $invoices = [];

        for ($i = 0; $i < $count; $i++) {
            $invoice = $this->readyInvoice();
            $this->payer ??= Client::findOrFail(Invoice::findOrFail($invoice['id'])->client_id);
            DB::table('invoices')->where('id', $invoice['id'])->update(['client_id' => $this->payer->id]);

            if ($condition === 'credit') {
                $this->patchJson("/api/invoices/{$invoice['id']}", ['condition' => 'credit', 'due_date' => now()->addDays(30)->toDateString()])->assertOk();
            }

            $invoices[] = $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
        }

        return $invoices;
    }

    private function total(array $invoice): int
    {
        return (int) round((float) $invoice['totals']['total']);
    }

    private function balance(array $invoice): string
    {
        return $this->getJson("/api/invoices/{$invoice['id']}")->assertOk()->json('data.payment_summary.balance');
    }

    /**
     * @param  array<int, int>  $amounts  importe del cobro por factura
     */
    private function body(array $invoices, array $amounts, array $overrides = []): array
    {
        $payments = [];

        foreach ($invoices as $index => $invoice) {
            $payments[] = ['invoice_id' => $invoice['id'], 'amount' => $amounts[$index]];
        }

        return [
            'client_id' => $this->payer->id,
            'method' => 'transfer',
            'batch_date' => today()->toDateString(),
            'reference' => 'TRF-889900',
            'bank' => 'Banco Continental',
            'transfer_amount' => array_sum($amounts),
            'payments' => $payments,
            ...$overrides,
        ];
    }

    private function withholding(array $invoice, int $amount, array $overrides = []): array
    {
        return [
            'invoice_id' => $invoice['id'],
            'tax' => 'vat',
            'amount' => $amount,
            'certificate_number' => '001-001-0000123',
            'certificate_stamp_number' => '17000001',
            'withholding_date' => today()->toDateString(),
            ...$overrides,
        ];
    }

    /**
     * El ejemplo del diseño (sección 3), a escala: tres facturas a crédito, una retención en la primera, la última
     * pagada en parte. Saldos después: 0, 0 y 30.000.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    private function exampleBody(): array
    {
        $invoices = $this->invoices(3);
        [$a, $b, $c] = array_map(fn (array $invoice) => $this->total($invoice), $invoices);
        $body = $this->body($invoices, [$a - 10000, $b, $c - 30000], ['withholdings' => [$this->withholding($invoices[0], 10000)]]);

        return [$invoices, $body];
    }

    private function register(array $body): array
    {
        return $this->postJson('/api/payment-batches', $body)->assertCreated()->json('data');
    }

    private function confirm(array $batch, array $overrides = [])
    {
        return $this->postJson("/api/payment-batches/{$batch['id']}/settlement", [
            'bank_account_id' => $this->account->id,
            'credited_on' => today()->toDateString(),
            'credited_amount' => (int) $batch['transfer_amount'] - 5000,
            'bank_charges' => 5000,
            ...$overrides,
        ]);
    }

    public function test_a_batch_pays_several_invoices_with_its_withholdings(): void
    {
        [$invoices, $body] = $this->exampleBody();

        $preview = $this->postJson('/api/payment-batches/preview', $body)->assertOk()->json('data');
        $this->assertSame('0.00', $preview['difference_amount']);
        $this->assertSame('10000.00', $preview['withholdings_total']);
        $this->assertSame(['0.00', '0.00', '30000.00'], array_column($preview['invoices'], 'balance_after'));
        $this->assertSame('10000.00', $preview['invoices'][0]['withholding_amount']);

        $batch = $this->register($body);
        $this->assertStringStartsWith('LOT-', $batch['code']);
        $this->assertSame('registered', $batch['status']['value']);
        $this->assertSame($this->payer->id, $batch['client']['id']);
        $this->assertSame(3, $batch['invoices_count']);
        $this->assertCount(3, $batch['payments']);
        $this->assertCount(1, $batch['withholdings']);
        $this->assertNull($batch['settlement']);

        foreach ($batch['payments'] as $index => $payment) {
            // Un cobro común por factura, con su recibo (facturas a crédito) y los datos de la transferencia.
            $this->assertSame($invoices[$index]['id'], $payment['invoice_id']);
            $this->assertStringStartsWith('REC-', $payment['receipt_number']);
            $this->assertSame('registered', $payment['status']['value']);
        }

        $this->assertSame(['0.00', '0.00', '30000.00'], array_map(fn (array $invoice) => $this->balance($invoice), $invoices));

        $payment = $this->getJson("/api/payments/{$batch['payments'][0]['id']}")
            ->assertOk()
            ->assertJsonPath('data.payment_batch.code', $batch['code'])
            ->assertJsonPath('data.method.value', 'transfer')
            ->assertJsonPath('data.reference', 'TRF-889900')
            ->json('data');
        $this->assertSame(today()->toDateString(), $payment['payment_date']);
        $withholdings = $this->getJson("/api/invoices/{$invoices[0]['id']}/withholdings")->assertOk()->json('data');
        $this->assertSame($batch['code'], $withholdings[0]['payment_batch']['code']);

        // En la bandeja, el lote es una fila; sus cobros no figuran sueltos (regla 12).
        $this->getJson('/api/payment-settlements/pending')->assertOk()->assertJsonPath('meta.pagination.total', 0);
        $this->getJson('/api/payment-batches?settlement_status=pending')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.0.code', $batch['code'])
            ->assertJsonPath('data.0.pending_days', 0);
        $this->getJson("/api/payment-batches?search={$batch['code']}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/payment-batches/{$batch['id']}")->assertOk()->assertJsonPath('data.withholdings.0.amount', '10000.00');

        $this->assertTrue(AuditLog::where('auditable_type', 'payment_batch')->where('auditable_id', $batch['id'])->where('event', 'created')->exists());
    }

    public function test_the_transfer_is_imputed_entirely(): void
    {
        $invoices = $this->invoices(2);
        $body = $this->body($invoices, [50000, 40000]);

        // Excedente sin la marca del remanente: no se registra (opción B; con la marca, COB-07, el test siguiente).
        $over = [...$body, 'transfer_amount' => 100000];
        $this->assertSame('10000.00', $this->postJson('/api/payment-batches/preview', $over)->assertOk()->json('data.difference_amount'));
        $this->postJson('/api/payment-batches', $over)
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'PAYMENT_BATCH_AMOUNT_MISMATCH')
            ->assertJsonStructure(['errors' => ['transfer_amount']]);

        // Imputación de más que la transferencia.
        $this->postJson('/api/payment-batches', [...$body, 'transfer_amount' => 80000])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'PAYMENT_BATCH_AMOUNT_MISMATCH');

        $this->assertSame(0, Payment::count());
        $this->assertSame(0, PaymentBatch::count());
    }

    public function test_the_remainder_becomes_a_credit_of_the_payer_when_marked(): void
    {
        // COB-07, regla 4: con una sola factura y la marca, el sobrante queda como saldo a favor del pagador.
        $invoices = $this->invoices(1);
        $body = [...$this->body($invoices, [50000]), 'transfer_amount' => 80000];
        $this->postJson('/api/payment-batches', $body)->assertUnprocessable()->assertJsonValidationErrors(['payments']);

        $marked = [...$body, 'credit_remainder' => true];
        $this->assertSame('30000.00', $this->postJson('/api/payment-batches/preview', $marked)->assertOk()->json('data.credit_remainder_amount'));
        $batch = $this->register($marked);
        $this->assertSame('30000.00', $batch['credit_remainder_amount']);
        $this->assertSame('30000.00', $batch['client_credit']['amount']);
        $credit = ClientCredit::findOrFail($batch['client_credit']['id']);
        $this->assertSame('payment_batch', $credit->origin->value);
        $this->assertSame($this->payer->id, $credit->client_id);

        // La marca no cubre una imputación de más que la transferencia.
        $this->postJson('/api/payment-batches', [...$marked, 'transfer_amount' => 40000])
            ->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_BATCH_AMOUNT_MISMATCH');

        // P-6: una transferencia que no se sabe imputar queda entera como saldo a favor, sin facturas.
        $whole = $this->register([...$this->body([], []), 'transfer_amount' => 120000, 'reference' => 'TRF-0001', 'credit_remainder' => true]);
        $this->assertSame(0, $whole['invoices_count']);
        $this->assertSame('120000.00', $whole['client_credit']['amount']);

        // Con su saldo a favor aplicado, el lote no se anula; sin uso, se anula y el saldo con él (regla 13).
        $target = $this->invoices(1)[0];
        $application = $this->postJson("/api/client-credits/{$credit->id}/applications", ['invoice_id' => $target['id'], 'amount' => 10000])
            ->assertCreated()->json('data');
        $this->postJson("/api/payment-batches/{$batch['id']}/cancel", ['reason' => 'Mal cargado'])
            ->assertStatus(409)->assertJsonPath('error_code', 'PAYMENT_BATCH_CREDIT_USED');
        $this->postJson("/api/client-credit-applications/{$application['id']}/cancel", ['reason' => 'Prueba'])->assertOk();
        $this->postJson("/api/payment-batches/{$batch['id']}/cancel", ['reason' => 'Mal cargado'])->assertOk();
        $this->assertSame('cancelled', $credit->refresh()->status->value);
    }

    public function test_every_line_follows_the_rules_of_payments_and_withholdings(): void
    {
        $invoices = $this->invoices(2);
        $body = $this->body($invoices, [50000, 40000]);

        // Una sola factura, o la misma dos veces: es un cobro común.
        $this->postJson('/api/payment-batches', $this->body([$invoices[0]], [50000]))
            ->assertUnprocessable()->assertJsonValidationErrors('payments');
        $this->postJson('/api/payment-batches', $this->body([$invoices[0], $invoices[0]], [50000, 40000]))
            ->assertUnprocessable()->assertJsonValidationErrors('payments.1.invoice_id');
        // Cheque sin banco.
        $this->postJson('/api/payment-batches', [...$body, 'method' => 'check', 'bank' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('bank');

        // Factura de otro pagador.
        $other = $this->invoices(1)[0];
        DB::table('invoices')->where('id', $other['id'])->update(['client_id' => Client::create([
            'document_number' => 'QA-'.self::uniqueDigits(6), 'first_name' => 'Otro', 'last_name' => 'Pagador', 'phone' => '0981'.random_int(100000, 999999), 'email' => 'qa-'.self::uniqueDigits(6).'@example.com',
        ])->id]);
        $this->postJson('/api/payment-batches', $this->body([$invoices[0], $other], [50000, 40000]))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'PAYMENT_BATCH_INVOICE_PAYER')
            ->assertJsonStructure(['errors' => ['payments.1.invoice_id']]);

        // Cobro + retenciones sobre el saldo.
        $this->postJson('/api/payment-batches', $this->body($invoices, [$this->total($invoices[0]), 40000], [
            'withholdings' => [$this->withholding($invoices[0], 1000)],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'PAYMENT_BATCH_EXCEEDS_BALANCE')
            ->assertJsonStructure(['errors' => ['payments.0.amount']]);

        // Fecha anterior a la emisión.
        DB::table('invoices')->where('id', $invoices[1]['id'])->update(['issue_date' => today()->toDateString()]);
        $this->postJson('/api/payment-batches', [...$body, 'batch_date' => today()->subDay()->toDateString()])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'PAYMENT_DATE_BEFORE_ISSUE');

        // Retención de una factura que no está en el lote, o duplicada en el lote.
        $this->postJson('/api/payment-batches', [...$body, 'withholdings' => [$this->withholding($other, 1000)]])
            ->assertUnprocessable()->assertJsonValidationErrors('withholdings.0.invoice_id');
        $this->postJson('/api/payment-batches', [...$body, 'withholdings' => [
            $this->withholding($invoices[0], 1000),
            $this->withholding($invoices[0], 2000),
        ]])
            ->assertConflict()
            ->assertJsonPath('error_code', 'INVOICE_WITHHOLDING_DUPLICATE')
            ->assertJsonStructure(['errors' => ['withholdings.1.certificate_number']]);

        $this->assertSame(0, Payment::count());
    }

    public function test_cash_invoices_take_payments_but_not_withholdings(): void
    {
        $invoices = $this->invoices(2, 'cash');
        $body = $this->body($invoices, [50000, 40000]);

        $this->postJson('/api/payment-batches', [...$body, 'withholdings' => [$this->withholding($invoices[1], 1000)]])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'INVOICE_NOT_WITHHOLDABLE')
            ->assertJsonStructure(['errors' => ['withholdings.0.invoice_id']]);

        // Al contado, sin recibo.
        $batch = $this->register($body);
        $this->assertNull($batch['payments'][0]['receipt_number']);
    }

    public function test_a_draft_invoice_is_not_payable(): void
    {
        $invoices = $this->invoices(1);
        $draft = $this->readyInvoice();
        DB::table('invoices')->where('id', $draft['id'])->update(['client_id' => $this->payer->id]);

        $this->postJson('/api/payment-batches', $this->body([$invoices[0], $draft], [50000, 40000]))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'INVOICE_NOT_PAYABLE')
            ->assertJsonStructure(['errors' => ['payments.1.invoice_id']]);
    }

    /**
     * Regla 7: un error en la última línea revierte el lote entero, sin cobros, retenciones ni números consumidos.
     */
    public function test_an_error_in_the_last_line_rolls_back_the_whole_batch(): void
    {
        [$invoices, $body] = $this->exampleBody();

        $this->app->instance(InvoiceWithholdingService::class, new class(app(OperationPolicyService::class)) extends InvoiceWithholdingService
        {
            public function register(Invoice $invoice, array $data, User $user, ?PaymentBatch $batch = null): InvoiceWithholding
            {
                throw new InvoiceException('La retención falló al registrarse.', 422, 'INVOICE_NOT_WITHHOLDABLE');
            }
        });

        $this->postJson('/api/payment-batches', $body)
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'INVOICE_NOT_WITHHOLDABLE')
            ->assertJsonStructure(['errors' => ['withholdings.0.amount']]);

        $this->assertSame(0, Payment::count());
        $this->assertSame(0, PaymentBatch::count());
        $this->assertSame(0, InvoiceWithholding::count());
        $this->assertSame((string) $invoices[2]['totals']['total'], $this->balance($invoices[2]));

        // Ni el código del lote ni los recibos quedaron consumidos: las series vuelven a como estaban.
        $this->assertFalse(DB::table('document_sequences')->whereIn('key', ['payment_batch', 'receipt'])->exists());
        $this->postJson("/api/invoices/{$invoices[0]['id']}/payments", ['amount' => 1000, 'method' => 'transfer', 'reference' => 'TRF-1'])
            ->assertCreated()
            ->assertJsonPath('data.receipt_number', 'REC-000001');
    }

    public function test_the_batch_is_cancelled_entirely_and_only_entirely(): void
    {
        [$invoices, $body] = $this->exampleBody();
        $batch = $this->register($body);

        // Regla 10: ni el cobro ni la retención se anulan sueltos.
        $this->postJson("/api/payments/{$batch['payments'][0]['id']}/cancel", ['reason' => 'Mal cargado'])
            ->assertConflict()->assertJsonPath('error_code', 'PAYMENT_IN_BATCH');
        $this->postJson("/api/invoices/{$invoices[0]['id']}/withholdings/{$batch['withholdings'][0]['id']}/cancel", ['reason' => 'Mal cargada'])
            ->assertConflict()->assertJsonPath('error_code', 'WITHHOLDING_IN_BATCH');

        $cancelled = $this->postJson("/api/payment-batches/{$batch['id']}/cancel", ['reason' => 'Imputación equivocada', 'reason_code' => 'data_entry_error'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'Imputación equivocada')
            ->assertJsonPath('data.cancelled_by.id', $this->admin->id)
            ->json('data');
        $this->assertSame(['cancelled'], array_values(array_unique(array_column(array_column($cancelled['payments'], 'status'), 'value'))));
        $this->assertSame('cancelled', $cancelled['withholdings'][0]['status']['value']);
        $this->assertSame(
            array_map(fn (array $invoice) => (string) $invoice['totals']['total'], $invoices),
            array_map(fn (array $invoice) => $this->balance($invoice), $invoices)
        );

        $this->postJson("/api/payment-batches/{$batch['id']}/cancel", ['reason' => 'Otra vez'])
            ->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_BATCH_NOT_CANCELLABLE');
        // Un lote anulado no se acredita.
        $this->confirm($batch)->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_NOT_SETTLEABLE');

        // Mal cargado: se carga de nuevo (C4-D03).
        $this->register($body);
        $this->assertTrue(AuditLog::where('auditable_type', 'payment_batch')->where('auditable_id', $batch['id'])->where('event', 'updated')->exists());
    }

    public function test_cancelling_a_batch_can_wait_for_another_user(): void
    {
        $approver = $this->actingAsAdmin();
        Sanctum::actingAs($this->admin);
        $this->patchJson('/api/operation-policies/payment_batch_cancel', ['mode' => 'second_user'])->assertOk();
        [, $body] = $this->exampleBody();
        $batch = $this->register($body);

        $approval = $this->postJson("/api/payment-batches/{$batch['id']}/cancel", ['reason' => 'Transferencia duplicada'])
            ->assertStatus(202)
            ->assertJsonPath('data.operation.value', 'payment_batch_cancel')
            ->assertJsonPath('data.amount', $batch['transfer_amount'])
            ->assertJsonPath('data.document.label', "El lote de pago {$batch['code']}")
            ->assertJsonPath('data.document.payment_batch_id', $batch['id'])
            ->json('data');
        $this->getJson("/api/payment-batches/{$batch['id']}")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'registered')
            ->assertJsonPath('data.pending_approval.id', $approval['id']);

        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$approval['id']}/approve")->assertOk();
        $cancelled = PaymentBatch::findOrFail($batch['id']);
        $this->assertSame('cancelled', $cancelled->status->value);
        // La traza queda a nombre de quien pidió anular (SEG-04, P-2).
        $this->assertSame($this->admin->id, $cancelled->cancelled_by);
        $this->assertSame(0, Payment::where('payment_batch_id', $batch['id'])->registered()->count());
    }

    public function test_the_batch_is_settled_once_as_one_bank_movement(): void
    {
        [$invoices, $body] = $this->exampleBody();
        $batch = $this->register($body);
        $balances = array_map(fn (array $invoice) => $this->balance($invoice), $invoices);
        $payment = $batch['payments'][0];

        // Regla 12: un cobro del lote no se acredita ni se rechaza suelto.
        $this->postJson("/api/payments/{$payment['id']}/settlement", [
            'bank_account_id' => $this->account->id, 'credited_on' => today()->toDateString(), 'credited_amount' => (int) $payment['amount'],
        ])->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_IN_BATCH');
        $this->postJson("/api/payments/{$payment['id']}/settlement/reject", ['reason' => 'No llegó'])
            ->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_IN_BATCH');

        // Fecha anterior al lote.
        $this->confirm($batch, ['credited_on' => today()->subDay()->toDateString()])
            ->assertUnprocessable()->assertJsonPath('error_code', 'SETTLEMENT_DATE_BEFORE_PAYMENT');
        // Con diferencia, el motivo es obligatorio.
        $this->confirm($batch, ['bank_charges' => 0])->assertUnprocessable()->assertJsonValidationErrors('difference_reason');

        // El extracto muestra la transferencia menos 5.000 de gastos: sin diferencia.
        $settlement = $this->confirm($batch, ['notes' => 'Extracto del día.'])
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'confirmed')
            ->assertJsonPath('data.bank_charges', '5000.00')
            ->assertJsonPath('data.difference_amount', '0.00')
            ->assertJsonPath('data.payment_batch.code', $batch['code'])
            ->json('data');

        // Cada cobro, acreditado por su importe; el saldo de las facturas no cambia.
        $this->getJson("/api/payments/{$payment['id']}")
            ->assertOk()
            ->assertJsonPath('data.settlement.status.value', 'confirmed')
            ->assertJsonPath('data.settlement.bank_account_name', 'Itaú corriente');
        $line = $this->getJson('/api/payment-settlements?status=confirmed')->assertOk()->assertJsonCount(3, 'data')->json('data.0');
        $this->assertSame($line['payment']['amount'], $line['credited_amount']);
        $this->assertSame($batch['code'], $line['payment_batch']['code']);
        $this->assertSame($balances, array_map(fn (array $invoice) => $this->balance($invoice), $invoices));
        $this->getJson('/api/payment-batches?settlement_status=pending')->assertOk()->assertJsonPath('meta.pagination.total', 0);
        $this->getJson('/api/payment-batches?settlement_status=confirmed')->assertOk()->assertJsonPath('data.0.settlement.status.value', 'confirmed');

        // Acreditado: ni otra acreditación, ni anular el lote, ni anular la fila de un cobro suelta.
        $this->confirm($batch)->assertConflict()->assertJsonPath('error_code', 'PAYMENT_ALREADY_SETTLED');
        $this->postJson("/api/payment-batches/{$batch['id']}/cancel", ['reason' => 'Mal cargado'])
            ->assertConflict()->assertJsonPath('error_code', 'PAYMENT_BATCH_SETTLED');
        $this->postJson("/api/payment-settlements/{$line['id']}/cancel", ['reason' => 'Prueba'])
            ->assertConflict()->assertJsonPath('error_code', 'SETTLEMENT_NOT_CANCELLABLE');

        // Anulada la acreditación del lote, el lote vuelve a pendientes y se puede anular.
        $this->postJson("/api/payment-batch-settlements/{$settlement['id']}/cancel", ['reason' => 'Cuenta equivocada'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled');
        $this->assertSame(0, Payment::where('payment_batch_id', $batch['id'])->whereHas('settlements', fn ($q) => $q->open())->count());
        $this->getJson('/api/payment-batches?settlement_status=pending')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->postJson("/api/payment-batches/{$batch['id']}/cancel", ['reason' => 'Mal cargado'])->assertOk();
    }

    public function test_a_settlement_difference_waits_for_another_user_when_the_policy_asks_for_it(): void
    {
        $approver = $this->actingAsAdmin();
        Sanctum::actingAs($this->admin);
        $this->patchJson('/api/operation-policies/settlement_difference', ['mode' => 'second_user'])->assertOk();
        [, $body] = $this->exampleBody();
        $batch = $this->register($body);

        $approval = $this->confirm($batch, ['bank_charges' => 0, 'difference_reason' => 'Gastos no informados'])
            ->assertStatus(202)
            ->assertJsonPath('data.operation.value', 'settlement_difference')
            ->assertJsonPath('data.amount', '5000.00')
            ->assertJsonPath('data.document.label', "El lote de pago {$batch['code']}")
            ->assertJsonPath('data.document.payment_batch_id', $batch['id'])
            ->json('data');
        $settlement = PaymentBatchSettlement::where('status', 'awaiting_approval')->sole();
        $this->assertSame(['awaiting_approval'], $settlement->lines()->pluck('status')->map->value->unique()->values()->all());
        $this->postJson("/api/payment-batches/{$batch['id']}/cancel", ['reason' => 'Mal cargado'])
            ->assertConflict()->assertJsonPath('error_code', 'PAYMENT_BATCH_SETTLED');

        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$approval['id']}/approve")->assertOk();
        $this->assertSame('confirmed', $settlement->fresh()->status->value);
        $this->assertSame(['confirmed'], $settlement->lines()->pluck('status')->map->value->unique()->values()->all());

        // Rechazada otra diferencia: la acreditación se anula con sus filas y el lote vuelve a pendientes.
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/payment-batch-settlements/{$settlement->id}/cancel", ['reason' => 'Prueba'])->assertOk();
        $retry = $this->confirm($batch, ['bank_charges' => 0, 'difference_reason' => 'Gastos no informados'])->assertStatus(202)->json('data');
        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$retry['id']}/reject", ['notes' => 'Falta el extracto'])->assertOk();
        $dropped = PaymentBatchSettlement::latest('id')->firstOrFail();
        $this->assertSame('cancelled', $dropped->status->value);
        $this->assertNull($dropped->open_payment_batch_id);
        $this->assertSame(['cancelled'], $dropped->lines()->pluck('status')->map->value->unique()->values()->all());
        $this->getJson('/api/payment-batches?settlement_status=pending')->assertOk()->assertJsonPath('meta.pagination.total', 1);
    }

    public function test_the_cashier_registers_and_rejects_and_the_administrator_is_told(): void
    {
        [, $body] = $this->exampleBody();
        $cashier = $this->actingAsRole('cajero');

        $this->postJson('/api/payment-batches/preview', $body)->assertOk();
        $batch = $this->register($body);
        $this->getJson('/api/payment-batches')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson("/api/payment-batches/{$batch['id']}")->assertOk();
        // Anular es del administrador (SEG-02).
        $this->postJson("/api/payment-batches/{$batch['id']}/cancel", ['reason' => 'Mal cargado'])->assertForbidden();

        $rejected = $this->postJson("/api/payment-batches/{$batch['id']}/settlement/reject", ['reason' => 'No figura en el extracto'])
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'rejected')
            ->assertJsonPath('data.batch_needs_cancel', true)
            ->json('data');
        // El detalle del lote también lo marca (la acreditación toma su lote sin otra consulta).
        $this->getJson("/api/payment-batches/{$batch['id']}")->assertJsonPath('data.settlement_detail.batch_needs_cancel', true);
        $this->assertSame(['rejected'], PaymentBatchSettlement::findOrFail($rejected['id'])->lines()->pluck('status')->map->value->unique()->values()->all());
        $this->assertFalse($cashier->notifications()->exists());
        $notification = $this->admin->notifications()->where('type', InternalNotificationType::PAYMENT_SETTLEMENT_REJECTED->value)->sole();
        $this->assertSame('payment_batch', $notification->data['subject']['type']);
        $this->assertSame($batch['id'], $notification->data['subject']['id']);

        // Con la acreditación rechazada, el administrador anula el lote.
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/payment-batches/{$batch['id']}/cancel", ['reason' => 'La transferencia no llegó'])->assertOk();
    }

    public function test_other_roles_do_not_see_the_batches(): void
    {
        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/payment-batches')->assertForbidden();
            $this->postJson('/api/payment-batches/preview', [])->assertForbidden();
        }
    }
}
