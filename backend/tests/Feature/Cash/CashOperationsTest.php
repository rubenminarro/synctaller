<?php

namespace Tests\Feature\Cash;

use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\InvoiceStamp;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Invoices\InvoiceTestCase;

/**
 * Cobros y pagos a proveedores en las sesiones de caja (COB-03 y COB-04, historial 2.171, reglas 6.41): qué sesión
 * toma cada operación, el ajuste D-07a, el arqueo con vuelto, otros medios y cheques, y las anulaciones antes y después
 * del cierre, también con SEG-04 (P-6 y P-7).
 */
class CashOperationsTest extends InvoiceTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->actingAsAdmin();
    }

    private function issuedInvoice(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        return $this->postJson("/api/invoices/{$this->readyInvoice()['id']}/issue")->assertOk()->json('data');
    }

    private function openSession(string $name = 'Caja mostrador', int $opening = 0, ?User $user = null): int
    {
        $user ??= $this->admin;
        $register = CashRegister::create(['name' => $name]);
        $register->users()->sync([$user->id]);

        $current = auth()->user();
        Sanctum::actingAs($user);
        $id = $this->postJson('/api/cash-sessions', ['cash_register_id' => $register->id, 'opening_amount' => $opening])
            ->assertCreated()
            ->json('data.id');
        Sanctum::actingAs($current);

        return $id;
    }

    private function pay(array $invoice, array $body)
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/payments", $body);
    }

    private function close(int $sessionId, int $counted)
    {
        return $this->postJson("/api/cash-sessions/{$sessionId}/close", ['counted_cash' => $counted, 'difference_reason' => 'Prueba']);
    }

    private function summary(int $sessionId): array
    {
        return $this->getJson("/api/cash-sessions/{$sessionId}")->assertOk()->json('data.summary');
    }

    private function receivedPurchase(int $total = 100000): array
    {
        return $this->purchase($this->createPartViaApi()['id'], 1, $total)->assertOk()->json('data');
    }

    public function test_operations_take_the_single_open_session_and_build_the_arqueo(): void
    {
        $invoice = $this->issuedInvoice();
        $sessionId = $this->openSession(opening: 50000);

        // Efectivo con vuelto: cuenta el monto, el vuelto se entregó en el momento.
        $cash = $this->pay($invoice, ['amount' => 100000, 'method' => 'cash', 'amount_received' => 150000])
            ->assertCreated()
            ->assertJsonPath('data.cash_session.id', $sessionId)
            ->assertJsonPath('data.cash_session.cash_register_name', 'Caja mostrador')
            ->assertJsonPath('data.cancel_cash_session', null)
            ->json('data');
        $this->pay($invoice, ['amount' => 30000, 'method' => 'card', 'reference' => 'VOU-1'])
            ->assertCreated()
            ->assertJsonPath('data.cash_session.id', $sessionId);
        $this->pay($invoice, ['amount' => 20000, 'method' => 'check', 'reference' => 'CH-77', 'bank' => 'Banco Uno'])
            ->assertCreated();

        $purchase = $this->receivedPurchase();
        $this->postJson("/api/purchases/{$purchase['id']}/payments", ['amount' => 40000, 'method' => 'cash'])
            ->assertCreated()
            ->assertJsonPath('data.cash_session.id', $sessionId);
        $this->postJson("/api/purchases/{$purchase['id']}/payments", ['amount' => 10000, 'method' => 'transfer', 'reference' => 'TR-1', 'bank' => 'Banco Dos'])
            ->assertCreated();

        // 50.000 + 100.000 − 40.000: tarjeta, cheque y transferencia no entran en el arqueo.
        $summary = $this->summary($sessionId);
        $this->assertSame('110000.00', $summary['expected_cash']);
        $this->assertSame('100000.00', $summary['breakdown']['payments']);
        $this->assertSame('40000.00', $summary['breakdown']['supplier_payments']);

        $byMethod = collect($summary['payments_by_method'])->keyBy('method');
        $this->assertSame(1, $byMethod['cash']['count']);
        $this->assertSame('30000.00', $byMethod['card']['total']);
        $this->assertSame('20000.00', $byMethod['check']['total']);
        $this->assertSame('10000.00', collect($summary['supplier_payments_by_method'])->firstWhere('method', 'transfer')['total']);

        // D-07b: los cheques, uno por uno.
        $this->assertCount(1, $summary['checks']);
        $this->assertSame('Banco Uno', $summary['checks'][0]['bank']);
        $this->assertSame('CH-77', $summary['checks'][0]['reference']);
        $this->assertSame($invoice['number'], $summary['checks'][0]['invoice_number']);

        $this->getJson("/api/payments?cash_session_id={$sessionId}")->assertOk()->assertJsonCount(3, 'data');
        $this->getJson("/api/supplier-payments?cash_session_id={$sessionId}")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/payments/{$cash['id']}")->assertOk()->assertJsonPath('data.cash_session.id', $sessionId);

        // Las notas de crédito (como las retenciones) no pasan por la caja: el esperado no cambia.
        $this->postJson("/api/invoices/{$invoice['id']}/credit-notes", [
            'number' => '001-001-0000901',
            'stamp_number' => '12345678',
            'issue_date' => now()->toDateString(),
            'reason' => 'Descuento acordado',
            'reason_code' => 'return',
            'items' => [['invoice_item_id' => $this->item($invoice, 'Cambio de embrague')['id'], 'amount' => 10000]],
        ])->assertCreated();
        $this->assertSame('110000.00', $this->summary($sessionId)['expected_cash']);

        $this->close($sessionId, 110000)->assertOk()->assertJsonPath('data.difference', '0.00');
    }

    public function test_the_session_is_chosen_among_several_and_the_setting_requires_one_for_cash(): void
    {
        $invoice = $this->issuedInvoice();

        // Sin sesión y con el ajuste apagado: fuera de caja, como antes.
        $this->pay($invoice, ['amount' => 1000, 'method' => 'cash'])
            ->assertCreated()
            ->assertJsonPath('data.cash_session', null);

        $this->patchJson('/api/system-settings/workshop', ['cash_session_required' => true])
            ->assertOk()
            ->assertJsonPath('data.cash_session_required', true);
        $this->getJson('/api/cash-sessions/current')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.session_required', true);

        $this->pay($invoice, ['amount' => 1000, 'method' => 'cash'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'CASH_SESSION_REQUIRED');
        $this->pay($invoice, ['amount' => 1000, 'method' => 'card', 'reference' => 'VOU-2'])
            ->assertCreated()
            ->assertJsonPath('data.cash_session', null);

        $purchase = $this->receivedPurchase();
        $this->postJson("/api/purchases/{$purchase['id']}/payments", ['amount' => 1000, 'method' => 'cash'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'CASH_SESSION_REQUIRED');

        // Dos cajas abiertas: hay que elegir.
        $first = $this->openSession('Caja 1');
        $second = $this->openSession('Caja 2');

        $this->pay($invoice, ['amount' => 1000, 'method' => 'card', 'reference' => 'VOU-3'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'CASH_SESSION_AMBIGUOUS');
        $this->pay($invoice, ['amount' => 1000, 'method' => 'cash', 'cash_session_id' => $second])
            ->assertCreated()
            ->assertJsonPath('data.cash_session.id', $second);

        // Una caja de otro usuario, una sesión cerrada y una inexistente.
        $foreign = $this->openSession('Caja 3', user: $this->actingAsRole('cajero'));
        Sanctum::actingAs($this->admin);
        $this->pay($invoice, ['amount' => 1000, 'method' => 'cash', 'cash_session_id' => $foreign])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'CASH_REGISTER_NOT_AUTHORIZED');

        $this->close($first, 0)->assertOk();
        $this->pay($invoice, ['amount' => 1000, 'method' => 'cash', 'cash_session_id' => $first])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'CASH_SESSION_NOT_OPEN');
        $this->pay($invoice, ['amount' => 1000, 'method' => 'cash', 'cash_session_id' => 999999])
            ->assertJsonValidationErrors('cash_session_id');

        // Con una sola abierta, la toma sin preguntar.
        $this->pay($invoice, ['amount' => 1000, 'method' => 'cash'])
            ->assertCreated()
            ->assertJsonPath('data.cash_session.id', $second);
        $this->postJson("/api/purchases/{$purchase['id']}/payments", ['amount' => 1000, 'method' => 'cash'])
            ->assertCreated()
            ->assertJsonPath('data.cash_session.id', $second);

        $this->assertSame(1, Payment::whereNull('cash_session_id')->where('method', 'cash')->count());
    }

    public function test_cancellations_stay_in_their_open_session_or_go_to_the_current_one(): void
    {
        $invoice = $this->issuedInvoice();
        $first = $this->openSession('Caja 1', 10000);

        $early = $this->pay($invoice, ['amount' => 30000, 'method' => 'cash'])->assertCreated()->json('data');
        $late = $this->pay($invoice, ['amount' => 50000, 'method' => 'cash'])->assertCreated()->json('data');
        $purchase = $this->receivedPurchase();
        $supplier = $this->postJson("/api/purchases/{$purchase['id']}/payments", ['amount' => 20000, 'method' => 'cash'])
            ->assertCreated()
            ->json('data');

        // Con su sesión abierta, la anulación queda ahí y compensa el efectivo.
        $this->postJson("/api/payments/{$early['id']}/cancel", ['reason' => 'Monto mal cargado'])
            ->assertOk()
            ->assertJsonPath('data.cancel_cash_session.id', $first);
        $summary = $this->summary($first);
        $this->assertSame('30000.00', $summary['breakdown']['payments_cancelled']);
        $this->assertSame('40000.00', $summary['expected_cash']); // 10.000 + 80.000 − 30.000 − 20.000

        $this->close($first, 40000)->assertOk();

        // Cerrada: la anulación va a una sesión abierta de quien anula y la cerrada no cambia.
        $second = $this->openSession('Caja 2', 100000);
        $this->postJson("/api/payments/{$late['id']}/cancel", ['reason' => 'Cobro duplicado'])
            ->assertOk()
            ->assertJsonPath('data.cash_session.id', $first)
            ->assertJsonPath('data.cancel_cash_session.id', $second);
        $this->postJson("/api/supplier-payments/{$supplier['id']}/cancel", ['reason' => 'Pago duplicado'])
            ->assertOk()
            ->assertJsonPath('data.cash_session.id', $first)
            ->assertJsonPath('data.cancel_cash_session.id', $second);

        $this->assertSame('40000.00', $this->summary($first)['expected_cash']);
        $this->assertSame('70000.00', $this->summary($second)['expected_cash']); // 100.000 − 50.000 + 20.000
        $this->assertSame('40000.00', CashSession::find($first)->counted_cash);

        // Sin sesión abierta y con el ajuste encendido, la anulación en efectivo se rechaza.
        $this->close($second, 70000)->assertOk();
        $other = $this->pay($invoice, ['amount' => 1000, 'method' => 'cash'])->assertCreated()->json('data');
        $this->assertNull($other['cash_session']);
        $this->patchJson('/api/system-settings/workshop', ['cash_session_required' => true])->assertOk();
        $this->postJson("/api/payments/{$other['id']}/cancel", ['reason' => 'Error'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'CASH_SESSION_REQUIRED');
        $this->assertSame('registered', Payment::find($other['id'])->status->value);
    }

    /**
     * P-7: la solicitud de SEG-04 guarda la sesión de la contrapartida; si se cierra antes de la aprobación, la
     * aprobación responde 409 y la solicitud sigue pendiente. P-6: con el cierre pendiente, la anulación espera.
     */
    public function test_cancellations_with_seg04_keep_the_session_chosen_when_requested(): void
    {
        $approver = $this->actingAsAdmin();
        Sanctum::actingAs($this->admin);
        $this->patchJson('/api/operation-policies/payment_cancel', ['mode' => 'second_user'])->assertOk();

        $invoice = $this->issuedInvoice();
        $first = $this->openSession('Caja 1');
        $payment = $this->pay($invoice, ['amount' => 25000, 'method' => 'cash'])->assertCreated()->json('data');

        $request = $this->postJson("/api/payments/{$payment['id']}/cancel", ['reason' => 'Monto mal cargado'])
            ->assertStatus(202)
            ->json('data');
        $this->assertSame($first, OperationApproval::find($request['id'])->cash_session_id);

        $this->close($first, 25000)->assertOk();

        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$request['id']}/approve")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'CASH_SESSION_NOT_OPEN');
        $this->assertSame('pending', OperationApproval::find($request['id'])->status->value);
        $this->assertSame('registered', Payment::find($payment['id'])->status->value);

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/operation-approvals/{$request['id']}/withdraw")->assertOk();
        $second = $this->openSession('Caja 2', 50000);
        $retry = $this->postJson("/api/payments/{$payment['id']}/cancel", ['reason' => 'Monto mal cargado'])
            ->assertStatus(202)
            ->json('data');
        $this->assertSame($second, OperationApproval::find($retry['id'])->cash_session_id);

        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$retry['id']}/approve")->assertOk();
        $cancelled = Payment::find($payment['id']);
        $this->assertSame('cancelled', $cancelled->status->value);
        $this->assertSame($first, $cancelled->cash_session_id);
        $this->assertSame($second, $cancelled->cancel_cash_session_id);
        $this->assertSame($this->admin->id, $cancelled->cancelled_by);
        $this->assertSame('25000.00', $this->summary($second)['expected_cash']);

        // P-6: con el cierre con diferencia pendiente, la anulación de un cobro de esa sesión espera.
        Sanctum::actingAs($this->admin);
        $this->patchJson('/api/operation-policies/payment_cancel', ['mode' => 'none'])->assertOk();
        $this->patchJson('/api/operation-policies/cash_session_difference', ['mode' => 'second_user'])->assertOk();
        $other = $this->pay($invoice, ['amount' => 5000, 'method' => 'cash'])->assertCreated()->json('data');
        $this->close($second, 1000)->assertStatus(202);

        $this->postJson("/api/payments/{$other['id']}/cancel", ['reason' => 'Error'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'CASH_SESSION_NOT_OPEN');
        $this->pay($invoice, ['amount' => 1000, 'method' => 'cash', 'cash_session_id' => $second])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'CASH_SESSION_NOT_OPEN');
    }
}
