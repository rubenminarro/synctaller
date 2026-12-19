<?php

namespace Tests\Feature\PaymentSettlements;

use App\Enums\InternalNotificationType;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\CardProcessor;
use App\Models\CardSettlement;
use App\Models\InvoiceStamp;
use App\Models\PaymentSettlement;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Invoices\InvoiceTestCase;

/**
 * Liquidaciones de tarjeta de las procesadoras (CON-02b, historial 2.194, reglas 6.49, docs/diseno-con-02.md). Una
 * liquidación acredita varios cobros con tarjeta con su comisión y sus retenciones; nunca cambia los cobros ni el
 * saldo de las facturas.
 */
class CardSettlementTest extends InvoiceTestCase
{
    private User $admin;

    private BankAccount $account;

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

    private function payment(array $invoice, string $method = 'card', int $amount = 110000, array $overrides = []): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/payments", [
            'amount' => $amount,
            'method' => $method,
            'reference' => $method === 'cash' ? null : 'VOU-'.self::uniqueDigits(),
            ...$overrides,
        ])->assertCreated()->json('data');
    }

    /**
     * El ejemplo del diseño (sección 3), a escala: cobros de 110.000 y 55.000, comisión del 3 % con IVA, retención de
     * IVA y de IRE. Neto esperado: 165.000 − 4.950 − 1.500 − 1.500 = 157.050.
     */
    private function body(array $first, array $second, array $overrides = []): array
    {
        return [
            'card_processor_id' => $this->processor->id,
            'bank_account_id' => $this->account->id,
            'document_number' => '001-001-0004567',
            'stamp_number' => '16543210',
            'document_date' => today()->toDateString(),
            'credited_on' => today()->toDateString(),
            'commission_vat_amount' => 450,
            'credited_amount' => 157050,
            'lines' => [
                ['payment_id' => $first['id'], 'commission_amount' => 3300, 'vat_withholding_amount' => 1000, 'income_withholding_amount' => 1000],
                ['payment_id' => $second['id'], 'commission_amount' => 1650, 'vat_withholding_amount' => 500, 'income_withholding_amount' => 500],
            ],
            ...$overrides,
        ];
    }

    private function balance(array $invoice): string
    {
        return $this->getJson("/api/invoices/{$invoice['id']}")->assertOk()->json('data.payment_summary.balance');
    }

    /**
     * Archivo subido real (no UploadedFile::fake(), que informa el tipo según la extensión del nombre).
     */
    private function pdf(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'csdoc');
        file_put_contents($path, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << >>\n%%EOF\n");

        return new UploadedFile($path, 'liquidacion.pdf', null, null, true);
    }

    public function test_a_settlement_credits_its_card_payments_and_leaves_the_balances_untouched(): void
    {
        $invoiceA = $this->issuedInvoice();
        $invoiceB = $this->issuedInvoice();
        $first = $this->payment($invoiceA);
        $second = $this->payment($invoiceB, 'card', 55000);
        $balanceA = $this->balance($invoiceA);
        $balanceB = $this->balance($invoiceB);

        $this->getJson('/api/payment-settlements/pending?method=card')->assertOk()->assertJsonPath('meta.pagination.total', 2);

        // Vista previa: los totales sin guardar (P-7).
        $this->postJson('/api/card-settlements/preview', [
            'commission_vat_amount' => 450,
            'credited_amount' => 157000,
            'lines' => $this->body($first, $second)['lines'],
        ])
            ->assertOk()
            ->assertJsonPath('data.gross_amount', '165000.00')
            ->assertJsonPath('data.commission_amount', '4950.00')
            ->assertJsonPath('data.vat_withholding_amount', '1500.00')
            ->assertJsonPath('data.income_withholding_amount', '1500.00')
            ->assertJsonPath('data.expected_net_amount', '157050.00')
            ->assertJsonPath('data.difference_amount', '-50.00')
            ->assertJsonPath('data.lines.0.net_amount', '104700.00')
            ->assertJsonPath('data.lines.1.net_amount', '52350.00');
        $this->assertSame(0, CardSettlement::count());

        $settlement = $this->postJson('/api/card-settlements', $this->body($first, $second, ['notes' => 'Extracto del día.']))
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'registered')
            ->assertJsonPath('data.processor.name', 'Bancard')
            ->assertJsonPath('data.bank_account.name', 'Itaú corriente')
            ->assertJsonPath('data.gross_amount', '165000.00')
            ->assertJsonPath('data.commission_vat_amount', '450.00')
            ->assertJsonPath('data.expected_net_amount', '157050.00')
            ->assertJsonPath('data.credited_amount', '157050.00')
            ->assertJsonPath('data.difference_amount', '0.00')
            ->assertJsonPath('data.lines_count', 2)
            ->assertJsonPath('data.lines.0.payment.id', $first['id'])
            ->assertJsonPath('data.lines.0.net_amount', '104700.00')
            ->assertJsonPath('data.lines.1.payment.invoice_number', $invoiceB['number'])
            ->assertJsonPath('data.lines.1.commission_amount', '1650.00')
            ->assertJsonPath('data.created_by.id', $this->admin->id)
            ->json('data');

        // Los cobros quedan acreditados, con la fecha y la cuenta de la liquidación; las facturas, igual.
        $this->assertSame($balanceA, $this->balance($invoiceA));
        $this->assertSame($balanceB, $this->balance($invoiceB));
        $this->getJson('/api/payment-settlements/pending')->assertOk()->assertJsonPath('meta.pagination.total', 0);
        $this->getJson("/api/payments/{$first['id']}")
            ->assertOk()
            ->assertJsonPath('data.amount', '110000.00')
            ->assertJsonPath('data.status.value', 'registered')
            ->assertJsonPath('data.settlement.status.value', 'confirmed')
            ->assertJsonPath('data.settlement.bank_account_name', 'Itaú corriente');
        $line = $this->getJson("/api/payment-settlements/{$settlement['lines'][0]['id']}")
            ->assertOk()
            ->assertJsonPath('data.credited_amount', '104700.00')
            ->assertJsonPath('data.commission_amount', '3300.00')
            ->assertJsonPath('data.vat_withholding_amount', '1000.00')
            ->assertJsonPath('data.card_settlement.document_number', '001-001-0004567')
            ->assertJsonPath('data.card_settlement.processor_name', 'Bancard')
            ->json('data');
        $this->assertSame($settlement['id'], $line['card_settlement']['id']);

        $this->getJson('/api/card-settlements?status=registered')->assertOk()->assertJsonPath('data.0.id', $settlement['id'])->assertJsonPath('data.0.lines_count', 2);
        $this->getJson('/api/card-settlements?search=4567')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/card-settlements?search=Otra')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/card-settlements/{$settlement['id']}")->assertOk()->assertJsonPath('data.notes', 'Extracto del día.');
        $this->assertTrue(AuditLog::where('auditable_type', 'card_settlement')->where('auditable_id', $settlement['id'])->where('event', 'created')->exists());
        $this->assertSame(2, AuditLog::where('auditable_type', 'payment_settlement')->where('event', 'created')->count());

        // Un cobro acreditado por la liquidación no se anula (regla 3), ni su línea sola (Q-3).
        $this->postJson("/api/payments/{$first['id']}/cancel", ['reason' => 'Mal cargado'])
            ->assertConflict()->assertJsonPath('error_code', 'PAYMENT_SETTLED');
        $this->postJson("/api/payment-settlements/{$line['id']}/cancel", ['reason' => 'Prueba'])
            ->assertConflict()->assertJsonPath('error_code', 'SETTLEMENT_NOT_CANCELLABLE');
    }

    public function test_what_cannot_be_settled_by_a_card_settlement(): void
    {
        $invoice = $this->issuedInvoice();
        $card = $this->payment($invoice, 'card', 50000);
        $other = $this->payment($invoice, 'card', 20000);
        $transfer = $this->payment($invoice, 'transfer', 1000);
        $cash = $this->payment($invoice, 'cash', 1000);
        $cancelled = $this->payment($invoice, 'card', 2000);
        $this->postJson("/api/payments/{$cancelled['id']}/cancel", ['reason' => 'Mal cargado'])->assertOk();
        $line = fn (array $payment) => ['payment_id' => $payment['id'], 'commission_amount' => 0];
        $body = fn (array $lines, array $overrides = []) => [
            ...$this->body($card, $other),
            'credited_amount' => 1,
            'commission_vat_amount' => 0,
            'difference_reason' => 'Prueba',
            'lines' => $lines,
            ...$overrides,
        ];

        foreach ([$transfer, $cash, $cancelled] as $payment) {
            $this->postJson('/api/card-settlements', $body([$line($card), $line($payment)]))
                ->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_NOT_SETTLEABLE');
        }

        // El mismo cobro dos veces, ningún cobro, y comisión o retenciones mayores que el cobro (Q-4).
        $this->postJson('/api/card-settlements', $body([$line($card), $line($card)]))
            ->assertUnprocessable()->assertJsonValidationErrors(['lines.0.payment_id']);
        $this->postJson('/api/card-settlements', $body([]))->assertUnprocessable()->assertJsonValidationErrors(['lines']);
        $this->postJson('/api/card-settlements', $body([
            ['payment_id' => $card['id'], 'commission_amount' => 30000, 'vat_withholding_amount' => 10000, 'income_withholding_amount' => 10001],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['lines.0.commission_amount']);
        $this->postJson('/api/card-settlements', $body([
            ['payment_id' => $card['id'], 'commission_amount' => 1500],
        ], ['commission_vat_amount' => 1501]))->assertUnprocessable()->assertJsonValidationErrors(['commission_vat_amount']);
        $this->postJson('/api/card-settlements', $body([
            ['payment_id' => $card['id'], 'commission_amount' => 1.5],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['lines.0.commission_amount']);

        // Fecha anterior al cobro más reciente, cuenta y procesadora inactivas.
        $this->postJson('/api/card-settlements', $body([$line($card)], ['credited_on' => today()->subDay()->toDateString()]))
            ->assertUnprocessable()->assertJsonPath('error_code', 'SETTLEMENT_DATE_BEFORE_PAYMENT');
        $this->account->update(['is_active' => false]);
        $this->postJson('/api/card-settlements', $body([$line($card)]))
            ->assertUnprocessable()->assertJsonPath('error_code', 'BANK_ACCOUNT_INACTIVE');
        $this->account->update(['is_active' => true]);
        $this->processor->update(['is_active' => false]);
        $this->postJson('/api/card-settlements', $body([$line($card)]))
            ->assertUnprocessable()->assertJsonPath('error_code', 'CARD_PROCESSOR_INACTIVE');
        $this->processor->update(['is_active' => true]);

        // Sin diferencia no hace falta motivo; con diferencia, sí.
        $this->postJson('/api/card-settlements', $body([$line($card)], ['difference_reason' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors(['difference_reason']);

        $this->assertSame(0, CardSettlement::count());
        $this->assertSame(0, PaymentSettlement::count());
    }

    public function test_a_payment_is_settled_once_and_a_number_is_not_repeated(): void
    {
        $invoice = $this->issuedInvoice();
        $first = $this->payment($invoice);
        $second = $this->payment($invoice, 'card', 55000);
        $third = $this->payment($invoice, 'card', 10000);
        $settlement = $this->postJson('/api/card-settlements', $this->body($first, $second))->assertCreated()->json('data');

        // El cobro ya está en una liquidación vigente.
        $this->postJson('/api/card-settlements', $this->body($first, $third, ['document_number' => '001-001-0004568', 'difference_reason' => 'Prueba']))
            ->assertConflict()->assertJsonPath('error_code', 'PAYMENT_ALREADY_SETTLED');
        // Un cobro con tarjeta no se confirma por su cuenta (CON-02a).
        $this->postJson("/api/payments/{$third['id']}/settlement", [
            'bank_account_id' => $this->account->id,
            'credited_on' => today()->toDateString(),
            'credited_amount' => 10000,
        ])->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_NOT_SETTLEABLE');

        // El mismo número, con la misma procesadora: duplicado; con otra, se admite.
        $thirdOnly = ['lines' => [['payment_id' => $third['id'], 'commission_amount' => 300]], 'credited_amount' => 9700, 'commission_vat_amount' => 27];
        $this->postJson('/api/card-settlements', [...$this->body($first, $second), ...$thirdOnly])
            ->assertConflict()->assertJsonPath('error_code', 'CARD_SETTLEMENT_DUPLICATED');
        $other = CardProcessor::create(['name' => 'Pagopar']);
        $this->postJson('/api/card-settlements', [...$this->body($first, $second), ...$thirdOnly, 'card_processor_id' => $other->id])
            ->assertCreated();

        // Anulada, el número queda libre y sus cobros vuelven a pendientes.
        $this->postJson("/api/card-settlements/{$settlement['id']}/cancel", ['reason' => 'Mal cargada', 'reason_code' => 'data_entry_error'])->assertOk();
        $this->postJson('/api/card-settlements', $this->body($first, $second))->assertCreated();
        $this->assertSame(2, CardSettlement::where('card_processor_id', $this->processor->id)->where('document_number', '001-001-0004567')->count());
    }

    public function test_the_administrator_cancels_a_settlement_and_its_payments_are_pending_again(): void
    {
        $invoice = $this->issuedInvoice();
        $first = $this->payment($invoice);
        $second = $this->payment($invoice, 'card', 55000);
        $balance = $this->balance($invoice);
        $settlement = $this->postJson('/api/card-settlements', $this->body($first, $second))->assertCreated()->json('data');

        $this->postJson("/api/card-settlements/{$settlement['id']}/cancel", [])
            ->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->postJson("/api/card-settlements/{$settlement['id']}/cancel", ['reason' => 'Número equivocado', 'reason_code' => 'wrong_data'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.cancelled_by.id', $this->admin->id)
            ->assertJsonPath('data.cancellation_reason', 'Número equivocado')
            ->assertJsonPath('data.cancellation_reason_code.value', 'wrong_data')
            ->assertJsonPath('data.lines.0.status.value', 'cancelled')
            ->assertJsonPath('data.lines.1.status.value', 'cancelled');
        $this->postJson("/api/card-settlements/{$settlement['id']}/cancel", ['reason' => 'Otra vez'])
            ->assertConflict()->assertJsonPath('error_code', 'SETTLEMENT_NOT_CANCELLABLE');

        $this->assertSame($balance, $this->balance($invoice));
        $this->getJson('/api/payment-settlements/pending?method=card')->assertOk()->assertJsonPath('meta.pagination.total', 2);
        $this->getJson("/api/payments/{$first['id']}")->assertOk()->assertJsonPath('data.settlement', null);
        // Ya sin acreditación vigente, el cobro se anula.
        $this->postJson("/api/payments/{$first['id']}/cancel", ['reason' => 'Mal cargado'])->assertOk();
        $this->assertSame(2, AuditLog::where('auditable_type', 'payment_settlement')->where('event', 'updated')->count());

        // Una cuenta o una procesadora usadas, también en una liquidación anulada, no se eliminan.
        $this->deleteJson("/api/bank-accounts/{$this->account->id}")->assertConflict()->assertJsonPath('error_code', 'BANK_ACCOUNT_IN_USE');
        $this->deleteJson("/api/card-processors/{$this->processor->id}")->assertConflict()->assertJsonPath('error_code', 'CARD_PROCESSOR_IN_USE');
    }

    public function test_a_difference_without_policy_is_recorded_with_its_reason(): void
    {
        $invoice = $this->issuedInvoice();
        $first = $this->payment($invoice);
        $second = $this->payment($invoice, 'card', 55000);

        $this->postJson('/api/card-settlements', $this->body($first, $second, ['credited_amount' => 157000, 'difference_reason' => 'Ajuste de la procesadora']))
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'registered')
            ->assertJsonPath('data.difference_amount', '-50.00')
            ->assertJsonPath('data.difference_reason', 'Ajuste de la procesadora')
            ->assertJsonPath('data.lines.0.status.value', 'confirmed');
    }

    /**
     * Q-1: la diferencia de una liquidación usa la misma política que la de una transferencia.
     */
    public function test_a_difference_waits_for_another_user_when_the_policy_asks_for_it(): void
    {
        $approver = $this->actingAsAdmin();
        Sanctum::actingAs($this->admin);
        $this->patchJson('/api/operation-policies/settlement_difference', ['mode' => 'second_user', 'min_amount' => 100])->assertOk();
        $invoice = $this->issuedInvoice();
        $first = $this->payment($invoice);
        $second = $this->payment($invoice, 'card', 55000);

        // Bajo el umbral: se registra sin aprobación.
        $small = $this->postJson('/api/card-settlements', $this->body($first, $second, ['credited_amount' => 157000, 'difference_reason' => 'Redondeo']))
            ->assertCreated()->json('data');
        $this->postJson("/api/card-settlements/{$small['id']}/cancel", ['reason' => 'Prueba'])->assertOk();

        $approval = $this->postJson('/api/card-settlements', $this->body($first, $second, ['credited_amount' => 150000, 'difference_reason' => 'Contracargo']))
            ->assertStatus(202)
            ->assertJsonPath('data.operation.value', 'settlement_difference')
            ->assertJsonPath('data.amount', '7050.00')
            ->assertJsonPath('data.document.label', 'La liquidación 001-001-0004567 de Bancard')
            ->assertJsonPath('data.document.invoice_id', null)
            ->json('data');
        $settlement = CardSettlement::where('status', 'awaiting_approval')->sole();
        $this->assertSame($settlement->id, $approval['document']['card_settlement_id']);
        $this->assertSame(['awaiting_approval'], $settlement->lines()->pluck('status')->map->value->unique()->values()->all());
        $this->assertTrue($approver->notifications()->where('type', InternalNotificationType::OPERATION_APPROVAL_REQUESTED->value)->exists());

        // Mientras espera, sus cobros no se acreditan de nuevo ni se anulan, y la liquidación no se anula.
        $this->postJson('/api/card-settlements', $this->body($first, $second, ['document_number' => '001-001-0009999']))
            ->assertConflict()->assertJsonPath('error_code', 'PAYMENT_ALREADY_SETTLED');
        $this->postJson("/api/payments/{$first['id']}/cancel", ['reason' => 'Mal cargado'])
            ->assertConflict()->assertJsonPath('error_code', 'PAYMENT_SETTLED');
        $this->postJson("/api/card-settlements/{$settlement->id}/cancel", ['reason' => 'Prueba'])
            ->assertConflict()->assertJsonPath('error_code', 'SETTLEMENT_NOT_CANCELLABLE');

        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$approval['id']}/approve")->assertOk();
        $this->assertSame('registered', $settlement->fresh()->status->value);
        $this->assertSame(['confirmed'], $settlement->lines()->pluck('status')->map->value->unique()->values()->all());

        // Rechazada otra diferencia: la liquidación se anula y los cobros vuelven a pendientes.
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/card-settlements/{$settlement->id}/cancel", ['reason' => 'Prueba'])->assertOk();
        $retry = $this->postJson('/api/card-settlements', $this->body($first, $second, ['credited_amount' => 150000, 'difference_reason' => 'Contracargo']))
            ->assertStatus(202)->json('data');
        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$retry['id']}/reject", ['notes' => 'Falta el comprobante'])->assertOk();
        $dropped = CardSettlement::find($retry['document']['card_settlement_id']);
        $this->assertSame('cancelled', $dropped->status->value);
        $this->assertNull($dropped->open_document_number);
        $this->assertSame('Diferencia no aprobada: Falta el comprobante', $dropped->cancellation_reason);
        $this->assertSame($approver->id, $dropped->cancelled_by);
        $this->getJson('/api/payment-settlements/pending?method=card')->assertOk()->assertJsonPath('meta.pagination.total', 2);
    }

    public function test_a_card_payment_that_was_not_paid_is_rejected_alone(): void
    {
        $invoice = $this->issuedInvoice();
        $card = $this->payment($invoice, 'card', 20000);

        $this->postJson("/api/payments/{$card['id']}/settlement/reject", ['reason' => 'Contracargo del emisor'])
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'rejected')
            ->assertJsonPath('data.card_settlement', null);
        $this->postJson('/api/card-settlements', [
            ...$this->body($card, $card),
            'lines' => [['payment_id' => $card['id'], 'commission_amount' => 0]],
            'credited_amount' => 20000,
        ])->assertConflict()->assertJsonPath('error_code', 'PAYMENT_ALREADY_SETTLED');
    }

    /**
     * P-5 y Q-2: la factura-liquidación se adjunta después de registrar, mientras la liquidación esté vigente.
     */
    public function test_the_settlement_document_is_attached_downloaded_and_removed(): void
    {
        $invoice = $this->issuedInvoice();
        $settlement = $this->postJson('/api/card-settlements', $this->body($this->payment($invoice), $this->payment($invoice, 'card', 55000)))
            ->assertCreated()
            ->assertJsonPath('data.documents', [])
            ->json('data');
        $url = "/api/card-settlements/{$settlement['id']}/documents";

        $document = $this->post($url, ['file' => $this->pdf(), 'notes' => 'Original.'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.original_name', 'liquidacion.pdf')
            ->assertJsonPath('data.mime', 'application/pdf')
            ->assertJsonMissingPath('data.path')
            ->json('data');
        $this->getJson("/api/card-settlements/{$settlement['id']}")->assertOk()->assertJsonPath('data.documents.0.id', $document['id']);

        $this->get("{$url}/{$document['id']}/download")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertTrue(AuditLog::where('event', 'downloaded')->where('auditable_type', 'card_settlement_document')->exists());

        $this->deleteJson("{$url}/{$document['id']}", [])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->deleteJson("{$url}/{$document['id']}", ['reason' => 'Era de otra liquidación'])->assertOk();
        $this->getJson("/api/card-settlements/{$settlement['id']}")->assertOk()->assertJsonPath('data.documents', []);
        $this->get("{$url}/{$document['id']}/download", ['Accept' => 'application/json'])->assertNotFound();

        // Anulada, sus adjuntos no cambian.
        $this->postJson("/api/card-settlements/{$settlement['id']}/cancel", ['reason' => 'Prueba'])->assertOk();
        $this->post($url, ['file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('error_code', 'CARD_SETTLEMENT_DOCUMENTS_LOCKED');
    }

    public function test_permissions_by_role(): void
    {
        $invoice = $this->issuedInvoice();
        $first = $this->payment($invoice);
        $second = $this->payment($invoice, 'card', 55000);

        // El cajero consulta, previsualiza, registra y adjunta; no anula.
        $this->actingAsRole('cajero');
        $this->postJson('/api/card-settlements/preview', ['lines' => $this->body($first, $second)['lines']])->assertOk();
        $settlement = $this->postJson('/api/card-settlements', $this->body($first, $second))->assertCreated()->json('data');
        $this->getJson('/api/card-settlements')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson("/api/card-settlements/{$settlement['id']}")->assertOk();
        $document = $this->post("/api/card-settlements/{$settlement['id']}/documents", ['file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertCreated()->json('data');
        $this->postJson("/api/card-settlements/{$settlement['id']}/cancel", ['reason' => 'Prueba'])->assertForbidden();

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/card-settlements')->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
            $this->getJson("/api/card-settlements/{$settlement['id']}")->assertForbidden();
            $this->postJson('/api/card-settlements/preview', ['lines' => $this->body($first, $second)['lines']])->assertForbidden();
            $this->postJson('/api/card-settlements', $this->body($first, $second))->assertForbidden();
            $this->postJson("/api/card-settlements/{$settlement['id']}/cancel", ['reason' => 'Prueba'])->assertForbidden();
            $this->post("/api/card-settlements/{$settlement['id']}/documents", ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertForbidden();
            $this->get("/api/card-settlements/{$settlement['id']}/documents/{$document['id']}/download", ['Accept' => 'application/json'])->assertForbidden();
            $this->deleteJson("/api/card-settlements/{$settlement['id']}/documents/{$document['id']}", ['reason' => 'Prueba'])->assertForbidden();
        }

        $this->assertSame('registered', CardSettlement::find($settlement['id'])->status->value);
    }
}
