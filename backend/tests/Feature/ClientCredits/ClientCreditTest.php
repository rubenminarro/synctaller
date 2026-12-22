<?php

namespace Tests\Feature\ClientCredits;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\CashRegister;
use App\Models\Client;
use App\Models\ClientCredit;
use App\Models\ClientRefund;
use App\Models\Invoice;
use App\Models\InvoiceStamp;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Invoices\InvoiceTestCase;

/**
 * Saldos a favor, aplicaciones y devoluciones (COB-07 y COB-09, historial 2.202, reglas 6.53,
 * docs/diseno-cob-saldos.md): la nota de crédito sobre lo cobrado, el remanente del lote, la aplicación a una factura,
 * la devolución con su caja y su aprobación, la baja y los bloqueos de la anulación.
 */
class ClientCreditTest extends InvoiceTestCase
{
    private User $admin;

    private ?Client $holder = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->actingAsAdmin();
    }

    /**
     * Factura emitida, al contado, del mismo titular (el cliente de la primera). Total 225.781: embrague 220.000,
     * tornillos 5.500 y aceite.
     */
    private function issuedInvoice(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $invoice = $this->readyInvoice();
        $this->holder ??= Client::findOrFail(Invoice::findOrFail($invoice['id'])->client_id);
        DB::table('invoices')->where('id', $invoice['id'])->update(['client_id' => $this->holder->id]);

        return $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    }

    private function total(array $invoice): int
    {
        return (int) round((float) $invoice['totals']['total']);
    }

    private function pay(array $invoice, int $amount)
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/payments", [
            'amount' => $amount, 'method' => 'transfer', 'reference' => 'TRF-1', 'bank' => 'Banco', 'payment_date' => today()->toDateString(),
        ]);
    }

    private function creditNote(array $invoice, int $amount, string $line = 'Cambio de embrague')
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/credit-notes", [
            'number' => '001-001-'.self::uniqueDigits(7),
            'stamp_number' => '12345678',
            'issue_date' => today()->toDateString(),
            'reason' => 'Descuento acordado con el cliente.',
            'reason_code' => 'return',
            'items' => [['invoice_item_id' => $this->item($invoice, $line)['id'], 'amount' => $amount]],
        ]);
    }

    private function summary(array $invoice): array
    {
        return $this->getJson("/api/invoices/{$invoice['id']}")->assertOk()->json('data.payment_summary');
    }

    /**
     * Una factura cobrada entera con una nota de 100.000: nace el saldo a favor de 100.000.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function creditFromPaidInvoice(int $amount = 100000): array
    {
        $invoice = $this->issuedInvoice();
        $this->pay($invoice, $this->total($invoice))->assertCreated();
        $note = $this->creditNote($invoice, $amount)->assertCreated()->json('data');

        return [$invoice, $this->getJson("/api/client-credits/{$note['client_credit']['id']}")->assertOk()->json('data')];
    }

    private function openSession(?User $user = null): int
    {
        $user ??= $this->admin;
        $register = CashRegister::create(['name' => 'Caja '.self::uniqueDigits(4)]);
        $register->users()->sync([$user->id]);

        $current = auth()->user();
        Sanctum::actingAs($user);
        $id = $this->postJson('/api/cash-sessions', ['cash_register_id' => $register->id, 'opening_amount' => 500000])->assertCreated()->json('data.id');
        Sanctum::actingAs($current);

        return $id;
    }

    private function account(): BankAccount
    {
        return BankAccount::create(['name' => 'Itaú corriente', 'bank_name' => 'Banco Itaú', 'account_type' => 'checking', 'account_number' => '700-'.self::uniqueDigits(6)]);
    }

    public function test_a_credit_note_over_a_paid_invoice_creates_a_credit_without_cancelling_the_payment(): void
    {
        $invoice = $this->issuedInvoice();
        $total = $this->total($invoice);
        // Cobrado todo menos 50.000; la nota de 150.000 deja la factura en cero y 100.000 a favor (regla 2).
        $this->pay($invoice, $total - 50000)->assertCreated();

        $note = $this->creditNote($invoice, 150000)->assertCreated()
            ->assertJsonPath('data.total', '150000.00')
            ->assertJsonPath('data.client_credit.amount', '100000.00')
            ->assertJsonPath('data.client_credit.available', '100000.00')
            ->assertJsonPath('data.client_credit.state.value', 'available')
            ->json('data');

        $summary = $this->summary($invoice);
        $this->assertSame('0.00', $summary['balance']);
        $this->assertSame('paid', $summary['status']);
        $this->assertSame('100000.00', $summary['generated_credit_total']);
        $this->assertSame(1, Payment::where('invoice_id', $invoice['id'])->registered()->count());

        $credit = ClientCredit::findOrFail($note['client_credit']['id']);
        $this->assertSame('credit_note', $credit->origin->value);
        $this->assertSame($this->holder->id, $credit->client_id);
        $this->assertStringStartsWith('SAF-', $credit->code);
        $this->assertTrue(AuditLog::where('auditable_type', 'client_credit')->where('auditable_id', $credit->id)->where('event', 'created')->exists());

        // El listado de facturas precarga las sumas nuevas y da el mismo saldo (regla 3).
        $listed = collect($this->getJson('/api/invoices?status=issued&per_page=50')->assertOk()->json('data'))->firstWhere('id', $invoice['id']);
        $this->assertSame('0.00', $listed['balance']);

        // Una nota dentro del saldo no crea nada.
        $other = $this->issuedInvoice();
        $this->creditNote($other, 1000)->assertCreated()->assertJsonPath('data.client_credit', null);
    }

    public function test_the_credit_is_applied_to_an_invoice_of_the_same_holder_and_respects_every_limit(): void
    {
        [$source, $credit] = $this->creditFromPaidInvoice();
        $target = $this->issuedInvoice();
        $targetTotal = $this->total($target);

        $url = "/api/client-credits/{$credit['id']}/applications";

        // Otro titular.
        $foreign = $this->readyInvoice();
        $foreign = $this->postJson("/api/invoices/{$foreign['id']}/issue")->assertOk()->json('data');
        $this->postJson($url, ['invoice_id' => $foreign['id'], 'amount' => 1000])
            ->assertStatus(422)->assertJsonPath('error_code', 'CLIENT_CREDIT_OTHER_CLIENT');

        // Más que lo disponible.
        $this->postJson($url, ['invoice_id' => $target['id'], 'amount' => 100001])
            ->assertStatus(422)->assertJsonPath('error_code', 'CLIENT_CREDIT_EXCEEDS_AVAILABLE');

        // Una factura en borrador no admite la aplicación.
        $draft = $this->readyInvoice();
        DB::table('invoices')->where('id', $draft['id'])->update(['client_id' => $this->holder->id]);
        $this->postJson($url, ['invoice_id' => $draft['id'], 'amount' => 1000])
            ->assertStatus(422)->assertJsonPath('error_code', 'INVOICE_NOT_PAYABLE');

        // Fecha anterior al saldo.
        $this->postJson($url, ['invoice_id' => $target['id'], 'amount' => 1000, 'application_date' => today()->subDay()->toDateString()])
            ->assertStatus(422)->assertJsonPath('error_code', 'CLIENT_CREDIT_DATE_INVALID');

        $application = $this->postJson($url, ['invoice_id' => $target['id'], 'amount' => 60000, 'notes' => 'Pedido del cliente'])
            ->assertCreated()
            ->assertJsonPath('data.amount', '60000.00')
            ->assertJsonPath('data.invoice_number', $target['number'])
            ->json('data');
        $this->assertStringStartsWith('APL-', $application['code']);

        $summary = $this->summary($target);
        $this->assertSame('60000.00', $summary['applied_credit_total']);
        $this->assertSame(number_format($targetTotal - 60000, 2, '.', ''), $summary['balance']);
        $this->assertSame('partial', $summary['status']);
        $this->getJson("/api/client-credits/{$credit['id']}")->assertOk()
            ->assertJsonPath('data.applied_total', '60000.00')
            ->assertJsonPath('data.available', '40000.00')
            ->assertJsonPath('data.applications.0.code', $application['code']);

        // Una factura con poco saldo: no se aplica más que su saldo.
        $this->pay($target, $targetTotal - 60000 - 10000)->assertCreated();
        $this->postJson($url, ['invoice_id' => $target['id'], 'amount' => 20000])
            ->assertStatus(422)->assertJsonPath('error_code', 'CLIENT_CREDIT_EXCEEDS_BALANCE');

        // El estado de cuenta cuadra: su saldo de cierre es la suma de los saldos de las facturas, y muestra lo disponible.
        $statement = $this->getJson("/api/clients/{$this->holder->id}/statement")->assertOk()->json('data');
        $this->assertSame('40000.00', $statement['summary']['credit_available']);
        // El borrador no figura en el estado de cuenta.
        $balances = collect([$source, $target])->reduce(fn (string $sum, array $invoice) => bcadd($sum, Invoice::findOrFail($invoice['id'])->balance(), 2), '0.00');
        $this->assertSame($balances, $statement['closing_balance']);
        $this->assertContains('credit_application', array_column($statement['movements'], 'type'));
        $this->assertContains('client_credit', array_column($statement['movements'], 'type'));

        // Una factura con saldos aplicados no se anula: primero la aplicación.
        $payment = Payment::where('invoice_id', $target['id'])->firstOrFail();
        $this->postJson("/api/payments/{$payment->id}/cancel", ['reason' => 'Prueba'])->assertOk();
        $this->postJson("/api/invoices/{$target['id']}/cancel", ['reason' => 'Prueba'])
            ->assertStatus(422)->assertJsonPath('error_code', 'INVOICE_HAS_CREDIT_APPLICATIONS');

        $this->postJson("/api/client-credit-applications/{$application['id']}/cancel", ['reason' => 'Aplicada por error'])
            ->assertOk()->assertJsonPath('data.status.value', 'cancelled');
        $this->postJson("/api/client-credit-applications/{$application['id']}/cancel", ['reason' => 'Otra vez'])
            ->assertStatus(422)->assertJsonPath('error_code', 'CLIENT_CREDIT_APPLICATION_NOT_CANCELLABLE');
        $this->assertSame('100000.00', $this->getJson("/api/client-credits/{$credit['id']}")->json('data.available'));
        $this->assertSame(number_format($targetTotal, 2, '.', ''), $this->summary($target)['balance']);
    }

    public function test_the_origin_is_not_cancelled_while_the_credit_is_used(): void
    {
        [$source, $credit] = $this->creditFromPaidInvoice();
        $target = $this->issuedInvoice();
        $note = Invoice::findOrFail($source['id'])->creditNotes()->firstOrFail();
        $payment = Payment::where('invoice_id', $source['id'])->firstOrFail();

        // Regla 14: el cobro de la factura de origen no se anula mientras su saldo a favor esté vigente.
        $this->postJson("/api/payments/{$payment->id}/cancel", ['reason' => 'Prueba'])
            ->assertStatus(409)->assertJsonPath('error_code', 'INVOICE_HAS_CLIENT_CREDIT');

        $application = $this->postJson("/api/client-credits/{$credit['id']}/applications", ['invoice_id' => $target['id'], 'amount' => 30000])
            ->assertCreated()->json('data');
        $this->postJson("/api/invoices/{$source['id']}/credit-notes/{$note->id}/cancel", ['reason' => 'Mal cargada'])
            ->assertStatus(409)->assertJsonPath('error_code', 'CREDIT_NOTE_CREDIT_USED');

        // Sin uso, la nota se anula y su saldo a favor con ella; la factura vuelve a estar cobrada sin saldo.
        $this->postJson("/api/client-credit-applications/{$application['id']}/cancel", ['reason' => 'Prueba'])->assertOk();
        $this->postJson("/api/invoices/{$source['id']}/credit-notes/{$note->id}/cancel", ['reason' => 'Mal cargada'])->assertOk();
        $this->assertSame('cancelled', ClientCredit::findOrFail($credit['id'])->status->value);
        $this->assertSame('0.00', $this->summary($source)['balance']);
        $this->getJson("/api/client-credits/{$credit['id']}")->assertOk()
            ->assertJsonPath('data.state.value', 'cancelled')
            ->assertJsonPath('data.available', '0.00');
        $this->postJson("/api/client-credits/{$credit['id']}/applications", ['invoice_id' => $target['id'], 'amount' => 1000])
            ->assertStatus(422)->assertJsonPath('error_code', 'CLIENT_CREDIT_NOT_AVAILABLE');
    }

    public function test_a_cash_refund_leaves_the_cash_session_and_prints_its_voucher(): void
    {
        [, $credit] = $this->creditFromPaidInvoice();
        $url = "/api/client-credits/{$credit['id']}/refunds";

        // En efectivo siempre hace falta una caja abierta (P-4), aunque el ajuste del taller no la exija.
        $this->postJson($url, ['amount' => 40000, 'method' => 'cash', 'reason' => 'El cliente pidió el dinero'])
            ->assertStatus(422)->assertJsonPath('error_code', 'CASH_SESSION_REQUIRED');

        $sessionId = $this->openSession();
        $refund = $this->postJson($url, ['amount' => 40000, 'method' => 'cash', 'reason' => 'El cliente pidió el dinero'])
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'registered')
            ->assertJsonPath('data.cash_session.id', $sessionId)
            ->assertJsonPath('data.created_by.id', $this->admin->id)
            ->json('data');
        $this->assertStringStartsWith('DEV-', $refund['code']);

        $summary = $this->getJson("/api/cash-sessions/{$sessionId}")->assertOk()->json('data.summary');
        $this->assertSame('460000.00', $summary['expected_cash']);
        $this->assertSame('40000.00', $summary['breakdown']['client_refunds']);

        $this->get("/api/client-refunds/{$refund['id']}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->getJson("/api/client-credits/{$credit['id']}")->assertOk()
            ->assertJsonPath('data.refunded_total', '40000.00')
            ->assertJsonPath('data.available', '60000.00');

        // Más que lo disponible.
        $this->postJson($url, ['amount' => 60001, 'method' => 'cash', 'reason' => 'Prueba'])
            ->assertStatus(422)->assertJsonPath('error_code', 'CLIENT_CREDIT_EXCEEDS_AVAILABLE');

        // Transferencia: cuenta y referencia obligatorias; no toca el efectivo.
        $this->postJson($url, ['amount' => 10000, 'method' => 'transfer', 'reason' => 'Prueba'])
            ->assertStatus(422)->assertJsonValidationErrors(['bank_account_id', 'reference']);
        $this->postJson($url, ['amount' => 10000, 'method' => 'transfer', 'bank_account_id' => $this->account()->id, 'reference' => 'TRF-55', 'reason' => 'Prueba'])
            ->assertCreated()->assertJsonPath('data.method.value', 'transfer');
        $this->assertSame('460000.00', $this->getJson("/api/cash-sessions/{$sessionId}")->json('data.summary.expected_cash'));

        // La sesión cierra; la anulación devuelve el efectivo en otra caja abierta de quien anula (D-07d).
        $this->postJson("/api/cash-sessions/{$sessionId}/close", ['counted_cash' => 460000])->assertOk();
        $this->postJson("/api/client-refunds/{$refund['id']}/cancel", ['reason' => 'No se entregó'])
            ->assertStatus(422)->assertJsonPath('error_code', 'CASH_SESSION_REQUIRED');
        $other = $this->openSession();
        $this->postJson("/api/client-refunds/{$refund['id']}/cancel", ['reason' => 'No se entregó'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.cancel_cash_session.id', $other);
        $this->assertSame('540000.00', $this->getJson("/api/cash-sessions/{$other}")->json('data.summary.expected_cash'));
        $this->assertSame('460000.00', $this->getJson("/api/cash-sessions/{$sessionId}")->json('data.summary.expected_cash'));
        $this->assertSame('90000.00', $this->getJson("/api/client-credits/{$credit['id']}")->json('data.available'));
    }

    public function test_a_refund_can_wait_for_another_user_and_reserves_the_amount(): void
    {
        $approver = $this->actingAsAdmin();
        Sanctum::actingAs($this->admin);
        $this->patchJson('/api/operation-policies/client_refund', ['mode' => 'second_user'])->assertOk();
        [, $credit] = $this->creditFromPaidInvoice();
        $account = $this->account();
        $body = ['amount' => 70000, 'method' => 'transfer', 'bank_account_id' => $account->id, 'reference' => 'TRF-9', 'reason' => 'Devolución pedida'];

        $approval = $this->postJson("/api/client-credits/{$credit['id']}/refunds", $body)
            ->assertStatus(202)
            ->assertJsonPath('data.operation.value', 'client_refund')
            ->assertJsonPath('data.amount', '70000.00')
            ->assertJsonPath('data.document.client_credit_id', $credit['id'])
            ->json('data');
        $refund = ClientRefund::firstOrFail();
        $this->assertSame('awaiting_approval', $refund->status->value);

        // Reserva el importe: no se puede devolver ni aplicar dos veces.
        $this->assertSame('30000.00', $this->getJson("/api/client-credits/{$credit['id']}")->json('data.available'));
        $this->postJson("/api/client-credits/{$credit['id']}/refunds", [...$body, 'amount' => 30001])
            ->assertStatus(422)->assertJsonPath('error_code', 'CLIENT_CREDIT_EXCEEDS_AVAILABLE');

        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$approval['id']}/approve")->assertOk();
        $refund->refresh();
        $this->assertSame('registered', $refund->status->value);
        // Quien autorizó (el aprobador) y quien ejecutó (quien pidió), C2-D04.
        $this->assertSame($approver->id, $refund->approved_by);
        $this->assertSame($this->admin->id, $refund->created_by);

        // Otra, rechazada: el importe vuelve a estar disponible.
        Sanctum::actingAs($this->admin);
        $second = $this->postJson("/api/client-credits/{$credit['id']}/refunds", [...$body, 'amount' => 30000])->assertStatus(202)->json('data');
        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$second['id']}/reject", ['notes' => 'No corresponde'])->assertOk();
        $this->assertSame('rejected', ClientRefund::latest('id')->firstOrFail()->status->value);
        $this->getJson("/api/client-credits/{$credit['id']}")->assertOk()
            ->assertJsonPath('data.available', '30000.00')
            ->assertJsonPath('data.refunds.1.status.value', 'rejected');
    }

    public function test_the_available_amount_is_written_off_with_a_reason_and_its_policy(): void
    {
        [, $credit] = $this->creditFromPaidInvoice();

        $this->postJson("/api/client-credits/{$credit['id']}/write-off", ['reason' => ''])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->postJson("/api/client-credits/{$credit['id']}/write-off", ['reason' => 'Resolución de la contadora del 22/12'])
            ->assertOk()
            ->assertJsonPath('data.written_off_amount', '100000.00')
            ->assertJsonPath('data.available', '0.00')
            ->assertJsonPath('data.state.value', 'used')
            ->assertJsonPath('data.written_off_by.id', $this->admin->id);
        $this->postJson("/api/client-credits/{$credit['id']}/write-off", ['reason' => 'Otra vez'])
            ->assertStatus(422)->assertJsonPath('error_code', 'CLIENT_CREDIT_NOT_AVAILABLE');

        // Con la política, espera a otro usuario.
        $approver = $this->actingAsAdmin();
        Sanctum::actingAs($this->admin);
        $this->patchJson('/api/operation-policies/client_credit_cancel', ['mode' => 'second_user'])->assertOk();
        [, $second] = $this->creditFromPaidInvoice(50000);
        $approval = $this->postJson("/api/client-credits/{$second['id']}/write-off", ['reason' => 'Cliente inubicable'])
            ->assertStatus(202)
            ->assertJsonPath('data.amount', '50000.00')
            ->assertJsonPath('data.document.label', "El saldo a favor {$second['code']}")
            ->json('data');
        $this->assertSame('50000.00', $this->getJson("/api/client-credits/{$second['id']}")->json('data.available'));
        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$approval['id']}/approve")->assertOk();
        $written = ClientCredit::findOrFail($second['id']);
        $this->assertSame('50000.00', $written->written_off_amount);
        $this->assertSame($this->admin->id, $written->written_off_by);
    }

    public function test_the_list_filters_by_state_and_age(): void
    {
        [, $first] = $this->creditFromPaidInvoice();
        [, $second] = $this->creditFromPaidInvoice(20000);
        $this->postJson("/api/client-credits/{$second['id']}/write-off", ['reason' => 'Resolución'])->assertOk();
        DB::table('client_credits')->where('id', $first['id'])->update(['credit_date' => today()->subDays(45)->toDateString()]);

        $ids = fn (string $query) => array_column($this->getJson("/api/client-credits?{$query}")->assertOk()->json('data'), 'id');

        $this->assertSame([$first['id']], $ids('state=available'));
        $this->assertSame([$second['id']], $ids('state=used'));
        $this->assertSame([$first['id']], $ids('min_age_days=30'));
        $this->assertSame([], $ids('min_age_days=60'));
        $this->assertSame([$second['id'], $first['id']], $ids("client_id={$this->holder->id}"));
        $this->assertSame(45, collect($this->getJson('/api/client-credits?state=available')->json('data'))->first()['age_days']);
    }

    public function test_permissions_by_role(): void
    {
        [$source, $credit] = $this->creditFromPaidInvoice();
        $target = $this->issuedInvoice();

        $cashier = $this->actingAsRole('cajero');
        $this->getJson('/api/client-credits')->assertOk();
        $this->getJson("/api/client-credits/{$credit['id']}")->assertOk();
        $application = $this->postJson("/api/client-credits/{$credit['id']}/applications", ['invoice_id' => $target['id'], 'amount' => 1000])
            ->assertCreated()->json('data');
        $this->postJson("/api/client-credit-applications/{$application['id']}/cancel", ['reason' => 'Prueba'])->assertForbidden();
        $this->postJson("/api/client-credits/{$credit['id']}/write-off", ['reason' => 'Prueba'])->assertForbidden();
        $sessionId = $this->openSession($cashier);
        $refund = $this->postJson("/api/client-credits/{$credit['id']}/refunds", ['amount' => 1000, 'method' => 'cash', 'reason' => 'Prueba'])
            ->assertCreated()->assertJsonPath('data.cash_session.id', $sessionId)->json('data');
        $this->postJson("/api/client-refunds/{$refund['id']}/cancel", ['reason' => 'Prueba'])->assertForbidden();

        $this->actingAsRole('recepcionista');
        $this->getJson('/api/client-credits')->assertForbidden();
        $this->getJson("/api/client-credits/{$credit['id']}")->assertForbidden();
        $this->get("/api/client-refunds/{$refund['id']}/pdf")->assertForbidden();
        $this->assertNotNull($source);
    }
}
