<?php

namespace Tests\Feature\PaymentSettlements;

use App\Enums\InternalNotificationType;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\InvoiceStamp;
use App\Models\PaymentSettlement;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Invoices\InvoiceTestCase;

/**
 * Acreditación de los cobros por transferencia y cheque (CON-02a, historial 2.192, reglas 6.49,
 * docs/diseno-con-02.md). La acreditación nunca cambia el cobro ni el saldo de la factura.
 */
class PaymentSettlementTest extends InvoiceTestCase
{
    private User $admin;

    private BankAccount $account;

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

    private function issuedInvoice(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $invoice = $this->readyInvoice();

        return $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    }

    private function payment(array $invoice, string $method = 'transfer', int $amount = 100000, array $overrides = []): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/payments", [
            'amount' => $amount,
            'method' => $method,
            'reference' => $method === 'cash' ? null : 'OP-'.self::uniqueDigits(),
            'bank' => $method === 'check' ? 'Banco Continental' : null,
            ...$overrides,
        ])->assertCreated()->json('data');
    }

    private function confirm(array $payment, array $overrides = [])
    {
        return $this->postJson("/api/payments/{$payment['id']}/settlement", [
            'bank_account_id' => $this->account->id,
            'credited_on' => today()->toDateString(),
            'credited_amount' => (int) $payment['amount'],
            ...$overrides,
        ]);
    }

    private function balance(array $invoice): string
    {
        return $this->getJson("/api/invoices/{$invoice['id']}")->assertOk()->json('data.payment_summary.balance');
    }

    public function test_confirming_a_transfer_leaves_the_payment_and_the_balance_untouched(): void
    {
        $invoice = $this->issuedInvoice();
        $transfer = $this->payment($invoice);
        $check = $this->payment($invoice, 'check', 50000);
        $this->payment($invoice, 'cash', 1000);
        $balance = $this->balance($invoice);

        // Pendientes: transferencia y cheque; el efectivo no se acredita.
        $this->getJson('/api/payment-settlements/pending')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('data.0.id', $transfer['id'])
            ->assertJsonPath('data.0.pending_days', 0)
            ->assertJsonPath('data.0.settlement', null);
        $this->getJson('/api/payment-settlements/pending?method=check')->assertOk()->assertJsonPath('data.0.id', $check['id']);

        $settlement = $this->confirm($transfer, ['bank_charges' => 0, 'notes' => 'Extracto del día.'])
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'confirmed')
            ->assertJsonPath('data.bank_account.name', 'Itaú corriente')
            ->assertJsonPath('data.credited_amount', '100000.00')
            ->assertJsonPath('data.difference_amount', '0.00')
            ->assertJsonPath('data.difference_reason', null)
            ->assertJsonPath('data.payment.invoice_number', $invoice['number'])
            ->assertJsonPath('data.created_by.id', $this->admin->id)
            ->json('data');

        $this->assertSame($balance, $this->balance($invoice));
        $this->getJson('/api/payment-settlements/pending')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson("/api/payments/{$transfer['id']}")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'registered')
            ->assertJsonPath('data.amount', '100000.00')
            ->assertJsonPath('data.settlement.status.value', 'confirmed')
            ->assertJsonPath('data.settlement.bank_account_name', 'Itaú corriente');
        // En la factura: la transferencia acreditada; el cheque pendiente y el efectivo, sin acreditación.
        $payments = collect($this->getJson("/api/invoices/{$invoice['id']}")->assertOk()->json('data.payments'))->keyBy('id');
        $this->assertSame('confirmed', $payments[$transfer['id']]['settlement']['status']['value']);
        $this->assertNull($payments[$check['id']]['settlement']);

        $this->getJson('/api/payment-settlements?status=confirmed')->assertOk()->assertJsonPath('data.0.id', $settlement['id']);
        $this->getJson("/api/payment-settlements?search={$invoice['number']}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/payment-settlements/{$settlement['id']}")->assertOk()->assertJsonPath('data.notes', 'Extracto del día.');
        $this->assertTrue(AuditLog::where('auditable_type', 'payment_settlement')->where('auditable_id', $settlement['id'])->where('event', 'created')->exists());
    }

    public function test_what_cannot_be_settled(): void
    {
        $invoice = $this->issuedInvoice();
        $cash = $this->payment($invoice, 'cash', 1000);
        $card = $this->payment($invoice, 'card', 2000);
        $transfer = $this->payment($invoice, 'transfer', 3000, ['payment_date' => today()->toDateString()]);
        $cancelled = $this->payment($invoice, 'transfer', 4000);
        $this->postJson("/api/payments/{$cancelled['id']}/cancel", ['reason' => 'Mal cargado'])->assertOk();

        $this->confirm($cash)->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_NOT_SETTLEABLE');
        $this->confirm($card)->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_NOT_SETTLEABLE');
        $this->confirm($cancelled)->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_NOT_SETTLEABLE');
        $this->postJson("/api/payments/{$cash['id']}/settlement/reject", ['reason' => 'No llegó'])
            ->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_NOT_SETTLEABLE');

        $this->confirm($transfer, ['credited_on' => today()->subDay()->toDateString()])
            ->assertUnprocessable()->assertJsonPath('error_code', 'SETTLEMENT_DATE_BEFORE_PAYMENT');

        $this->account->update(['is_active' => false]);
        $this->confirm($transfer)->assertUnprocessable()->assertJsonPath('error_code', 'BANK_ACCOUNT_INACTIVE');
        $this->account->update(['is_active' => true]);

        $this->confirm($transfer, [
            'bank_account_id' => 999999,
            'credited_on' => today()->addDay()->toDateString(),
            'credited_amount' => 10.5,
            'bank_charges' => -1,
        ])->assertUnprocessable()->assertJsonValidationErrors(['bank_account_id', 'credited_on', 'credited_amount', 'bank_charges']);

        // Con diferencia, el motivo es obligatorio.
        $this->confirm($transfer, ['credited_amount' => 2500])
            ->assertUnprocessable()->assertJsonValidationErrors(['difference_reason']);

        $this->confirm($transfer)->assertCreated();
        $this->confirm($transfer)->assertConflict()->assertJsonPath('error_code', 'PAYMENT_ALREADY_SETTLED');
        $this->postJson("/api/payments/{$transfer['id']}/settlement/reject", ['reason' => 'No llegó'])
            ->assertConflict()->assertJsonPath('error_code', 'PAYMENT_ALREADY_SETTLED');

        $this->assertSame(1, PaymentSettlement::count());
    }

    public function test_a_difference_without_policy_is_recorded_with_its_reason(): void
    {
        $invoice = $this->issuedInvoice();
        $transfer = $this->payment($invoice);
        $balance = $this->balance($invoice);

        // Llegan 98.500 y el banco cobró 1.000 de comisión: faltan 500.
        $this->confirm($transfer, ['credited_amount' => 98500, 'bank_charges' => 1000, 'difference_reason' => 'Redondeo del banco'])
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'confirmed')
            ->assertJsonPath('data.bank_charges', '1000.00')
            ->assertJsonPath('data.difference_amount', '-500.00')
            ->assertJsonPath('data.difference_reason', 'Redondeo del banco');

        $this->assertSame($balance, $this->balance($invoice));
    }

    public function test_a_difference_waits_for_another_user_when_the_policy_asks_for_it(): void
    {
        $approver = $this->actingAsAdmin();
        Sanctum::actingAs($this->admin);
        $this->patchJson('/api/operation-policies/settlement_difference', ['mode' => 'second_user', 'min_amount' => 1000])
            ->assertOk()
            ->assertJsonPath('data.approvers_count', 2);

        $invoice = $this->issuedInvoice();
        $small = $this->payment($invoice, 'transfer', 10000);
        $large = $this->payment($invoice, 'transfer', 20000);
        $rejected = $this->payment($invoice, 'check', 30000);

        // Bajo el umbral, sin aprobación.
        $this->confirm($small, ['credited_amount' => 9500, 'difference_reason' => 'Comisión no informada'])
            ->assertCreated()->assertJsonPath('data.status.value', 'confirmed');

        // Desde el umbral, la acreditación espera; el cobro no se acredita de nuevo ni se anula.
        $approval = $this->confirm($large, ['credited_amount' => 21000, 'difference_reason' => 'Pagó de más'])
            ->assertStatus(202)
            ->assertJsonPath('data.operation.value', 'settlement_difference')
            ->assertJsonPath('data.amount', '1000.00')
            ->assertJsonPath('data.document.invoice_number', $invoice['number'])
            ->json('data');
        $settlement = PaymentSettlement::where('payment_id', $large['id'])->sole();
        $this->assertSame('awaiting_approval', $settlement->status->value);
        $this->confirm($large)->assertConflict()->assertJsonPath('error_code', 'PAYMENT_ALREADY_SETTLED');
        $this->postJson("/api/payments/{$large['id']}/cancel", ['reason' => 'Prueba'])->assertConflict()->assertJsonPath('error_code', 'PAYMENT_SETTLED');
        $this->postJson("/api/payment-settlements/{$settlement->id}/cancel", ['reason' => 'Prueba'])
            ->assertConflict()->assertJsonPath('error_code', 'SETTLEMENT_NOT_CANCELLABLE');
        $this->getJson("/api/payment-settlements/{$settlement->id}")->assertOk()->assertJsonPath('data.pending_approval.id', $approval['id']);

        $this->assertTrue($approver->notifications()->where('type', InternalNotificationType::OPERATION_APPROVAL_REQUESTED->value)->exists());

        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$approval['id']}/approve")->assertOk();
        $this->assertSame('confirmed', $settlement->fresh()->status->value);

        // Rechazada la diferencia, la acreditación se anula y el cobro vuelve a pendientes.
        Sanctum::actingAs($this->admin);
        $second = $this->confirm($rejected, ['credited_amount' => 25000, 'difference_reason' => 'Faltan 5.000'])->assertStatus(202)->json('data');
        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$second['id']}/reject", ['notes' => 'Revisar el extracto'])->assertOk();

        $dropped = PaymentSettlement::where('payment_id', $rejected['id'])->sole();
        $this->assertSame('cancelled', $dropped->status->value);
        $this->assertNull($dropped->open_payment_id);
        $this->assertSame('Diferencia no aprobada: Revisar el extracto', $dropped->cancellation_reason);
        $this->assertSame($approver->id, $dropped->cancelled_by);
        $this->assertTrue($this->admin->notifications()->where('data->title', 'Acreditación rechazada')->exists());
        $this->getJson('/api/payment-settlements/pending')->assertOk()->assertJsonPath('data.0.id', $rejected['id']);

        Sanctum::actingAs($this->admin);
        $this->confirm($rejected)->assertCreated();
    }

    public function test_a_rejection_keeps_the_payment_and_warns_who_can_cancel_it(): void
    {
        $other = $this->actingAsAdmin();
        $cashier = $this->actingAsRole('cajero');

        Sanctum::actingAs($this->admin);
        $invoice = $this->issuedInvoice();
        $check = $this->payment($invoice, 'check');
        $card = $this->payment($invoice, 'card', 5000);
        $balance = $this->balance($invoice);

        Sanctum::actingAs($cashier);
        $settlement = $this->postJson("/api/payments/{$check['id']}/settlement/reject", ['reason' => 'Cheque devuelto sin fondos'])
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'rejected')
            ->assertJsonPath('data.bank_account', null)
            ->assertJsonPath('data.rejection_reason', 'Cheque devuelto sin fondos')
            ->assertJsonPath('data.payment_needs_cancel', true)
            ->json('data');
        // La tarjeta que la procesadora no pagó también se rechaza (regla 11).
        $this->postJson("/api/payments/{$card['id']}/settlement/reject", ['reason' => 'Contracargo'])->assertCreated();
        $this->postJson("/api/payments/{$check['id']}/settlement/reject", ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);

        $this->assertSame($balance, $this->balance($invoice));
        foreach ([$this->admin, $other] as $admin) {
            $notification = $admin->notifications()->where('type', InternalNotificationType::PAYMENT_SETTLEMENT_REJECTED->value)->first();
            $this->assertNotNull($notification);
            $this->assertSame(['type' => 'invoice', 'id' => $invoice['id'], 'code' => $invoice['number']], $notification->data['subject']);
        }
        $this->assertFalse($cashier->notifications()->where('type', InternalNotificationType::PAYMENT_SETTLEMENT_REJECTED->value)->exists());

        // El administrador anula el cobro: sale de "cobro a anular".
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/payments/{$check['id']}/cancel", ['reason' => 'Cheque rechazado'])->assertOk();
        $this->getJson("/api/payment-settlements/{$settlement['id']}")->assertOk()->assertJsonPath('data.payment_needs_cancel', false);
        $this->getJson('/api/payment-settlements/pending')->assertOk()->assertJsonPath('meta.pagination.total', 0);
    }

    public function test_the_administrator_cancels_a_settlement_and_the_payment_is_pending_again(): void
    {
        $invoice = $this->issuedInvoice();
        $transfer = $this->payment($invoice);
        $settlement = $this->confirm($transfer)->assertCreated()->json('data');

        $this->postJson("/api/payments/{$transfer['id']}/cancel", ['reason' => 'Mal cargado'])
            ->assertConflict()
            ->assertJsonPath('error_code', 'PAYMENT_SETTLED');

        $this->postJson("/api/payment-settlements/{$settlement['id']}/cancel", ['reason' => 'Cuenta equivocada', 'reason_code' => 'wrong_data'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'Cuenta equivocada')
            ->assertJsonPath('data.cancellation_reason_code.value', 'wrong_data')
            ->assertJsonPath('data.cancelled_by.id', $this->admin->id);
        $this->postJson("/api/payment-settlements/{$settlement['id']}/cancel", ['reason' => 'Otra vez'])
            ->assertConflict()->assertJsonPath('error_code', 'SETTLEMENT_NOT_CANCELLABLE');

        $this->getJson('/api/payment-settlements/pending')->assertOk()->assertJsonPath('data.0.id', $transfer['id']);
        $this->getJson("/api/payments/{$transfer['id']}")->assertOk()->assertJsonPath('data.settlement', null);

        // Se carga de nuevo; sin acreditación vigente, el cobro se puede anular.
        $this->confirm($transfer)->assertCreated();
        $this->assertSame(2, PaymentSettlement::where('payment_id', $transfer['id'])->count());
    }

    public function test_a_used_bank_account_is_not_deleted(): void
    {
        $invoice = $this->issuedInvoice();
        $settlement = $this->confirm($this->payment($invoice))->assertCreated()->json('data');
        $this->postJson("/api/payment-settlements/{$settlement['id']}/cancel", ['reason' => 'Prueba'])->assertOk();

        // También una acreditación anulada la usa.
        $this->deleteJson("/api/bank-accounts/{$this->account->id}")
            ->assertConflict()
            ->assertJsonPath('error_code', 'BANK_ACCOUNT_IN_USE');
        $this->patchJson("/api/bank-accounts/{$this->account->id}", ['is_active' => false])->assertOk();
        $this->assertNotNull($this->account->fresh());
    }

    public function test_permissions_by_role(): void
    {
        $invoice = $this->issuedInvoice();
        $first = $this->payment($invoice);
        $second = $this->payment($invoice, 'check', 5000);

        $this->actingAsRole('cajero');
        $this->getJson('/api/payment-settlements/pending')->assertOk();
        $settlement = $this->confirm($first)->assertCreated()->json('data');
        $this->postJson("/api/payments/{$second['id']}/settlement/reject", ['reason' => 'No llegó'])->assertCreated();
        $this->getJson('/api/payment-settlements')->assertOk()->assertJsonPath('meta.pagination.total', 2);
        $this->getJson("/api/payment-settlements/{$settlement['id']}")->assertOk();
        $this->postJson("/api/payment-settlements/{$settlement['id']}/cancel", ['reason' => 'Prueba'])->assertForbidden();

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/payment-settlements/pending')->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
            $this->getJson('/api/payment-settlements')->assertForbidden();
            $this->getJson("/api/payment-settlements/{$settlement['id']}")->assertForbidden();
            $this->confirm($first)->assertForbidden();
            $this->postJson("/api/payments/{$first['id']}/settlement/reject", ['reason' => 'No llegó'])->assertForbidden();
            $this->postJson("/api/payment-settlements/{$settlement['id']}/cancel", ['reason' => 'Prueba'])->assertForbidden();
        }

        $this->assertSame('confirmed', PaymentSettlement::find($settlement['id'])->status->value);
    }

    /**
     * La migración da los permisos a los roles de un taller ya creado, según la matriz; se revierte y repetirla no
     * duplica nada.
     */
    public function test_the_migration_applies_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000106_add_payment_settlement_permissions.php');
        $role = fn (string $name) => Role::findByName($name, 'api')->fresh()->permissions->pluck('name');
        $all = [
            'payment-settlements.index', 'payment-settlements.show', 'payment-settlements.confirm',
            'payment-settlements.reject', 'payment-settlements.cancel', 'payment-settlements.approve-difference',
        ];

        $migration->down();
        $this->assertSame(0, Permission::whereIn('name', $all)->count());

        $migration->up();
        $migration->up();

        $this->assertSame(6, Permission::whereIn('name', $all)->count());
        $this->assertEqualsCanonicalizing($all, $role('administrador')->intersect($all)->values()->all());
        $this->assertEqualsCanonicalizing(
            ['payment-settlements.index', 'payment-settlements.show', 'payment-settlements.confirm', 'payment-settlements.reject'],
            $role('cajero')->intersect($all)->values()->all()
        );

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $name) {
            $this->assertTrue($role($name)->intersect($all)->isEmpty(), $name);
        }
    }
}
