<?php

namespace Tests\Feature\OperationApprovals;

use App\Models\InvoiceStamp;
use App\Models\OperationApproval;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Invoices\InvoiceTestCase;

/**
 * SEG-04 (reglas de negocio 6.40, docs/diseno-seg-04.md): autorización adicional de las anulaciones financieras.
 */
class OperationApprovalTest extends InvoiceTestCase
{
    private User $requester;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requester = $this->actingAsAdmin();
    }

    private function as(User $user): void
    {
        Sanctum::actingAs($user);
    }

    /**
     * Un segundo administrador: sin él no se puede activar `second_user`. Deja la sesión en el solicitante.
     */
    private function secondAdmin(): User
    {
        $approver = $this->actingAsAdmin();
        $this->as($this->requester);

        return $approver;
    }

    private function policy(string $operation, array $body)
    {
        return $this->patchJson("/api/operation-policies/{$operation}", $body);
    }

    private function issuedInvoice(string $condition = 'cash'): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }
        $invoice = $this->readyInvoice();

        if ($condition === 'credit') {
            $this->patchJson("/api/invoices/{$invoice['id']}", [
                'condition' => 'credit',
                'due_date' => now()->addDays(30)->toDateString(),
            ])->assertOk();
        }

        return $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    }

    private function payment(array $invoice, int $amount = 100000): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/payments", ['amount' => $amount, 'method' => 'cash'])
            ->assertCreated()
            ->json('data');
    }

    private function withholding(array $invoice, array $overrides = []): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/withholdings", [
            'tax' => 'vat',
            'amount' => 10000,
            'certificate_number' => '001-001-'.random_int(1000000, 9999999),
            'certificate_stamp_number' => '17654321',
            'withholding_date' => now()->toDateString(),
            ...$overrides,
        ])->assertCreated()->json('data');
    }

    private function creditNote(array $invoice): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/credit-notes", [
            'number' => '001-001-'.self::uniqueDigits(7),
            'stamp_number' => '12345678',
            'issue_date' => now()->toDateString(),
            'reason' => 'El cliente reclamó la mano de obra.',
            'reason_code' => 'return',
            'items' => [['invoice_item_id' => $this->item($invoice, 'Cambio de embrague')['id'], 'amount' => 10000]],
        ])->assertCreated()->json('data');
    }

    public function test_with_none_the_cancellations_respond_as_before(): void
    {
        $invoice = $this->issuedInvoice();
        $payment = $this->payment($invoice);

        $this->getJson("/api/payments/{$payment['id']}")->assertOk()->assertJsonPath('data.pending_approval', null);
        $this->getJson("/api/invoices/{$invoice['id']}")->assertOk()->assertJsonPath('data.pending_approval', null);

        $this->postJson("/api/payments/{$payment['id']}/cancel", ['reason' => 'Monto mal cargado'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.pending_approval', null);

        $this->postJson("/api/invoices/{$invoice['id']}/cancel", ['reason' => 'Factura duplicada'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled');

        $this->assertSame(0, OperationApproval::count());
    }

    public function test_the_policies_list_the_catalog(): void
    {
        $policies = collect($this->getJson('/api/operation-policies')->assertOk()->json('data'))
            ->keyBy('operation.value');

        $this->assertSame([
            'invoice_cancel', 'payment_cancel', 'credit_note_cancel', 'withholding_cancel',
            'cash_session_difference', 'settlement_difference', 'payment_batch_cancel', 'client_refund', 'client_credit_cancel',
        ], $policies->keys()->all());
        // Las 4 anulaciones y, desde COB-04, el cierre de caja con diferencia, desde CON-02a, la acreditación con
        // diferencia, desde CON-03, la anulación de un lote de pago y, desde COB-07, la devolución y la baja de un saldo a
        // favor: todo el catálogo.
        $this->assertSame(9, $policies->where('available', true)->count());
        $this->assertTrue($policies['cash_session_difference']['available']);
        $this->assertTrue($policies['settlement_difference']['available']);
        $this->assertSame('none', $policies['payment_cancel']['mode']['value']);
        $this->assertSame(1, $policies['payment_cancel']['approvers_count']);
        $this->assertSame(1, $policies['client_refund']['approvers_count']);
    }

    public function test_second_user_needs_two_approvers(): void
    {
        $this->policy('payment_cancel', ['mode' => 'second_user'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'OPERATION_POLICY_NO_APPROVER');

        $this->policy('client_refund', ['mode' => 'second_user'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'OPERATION_POLICY_NO_APPROVER');

        $this->policy('unknown_operation', ['mode' => 'none'])->assertNotFound();

        $this->policy('payment_cancel', ['mode' => 'other'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mode']);

        // Los umbrales se guardan con `none`: no hace falta un segundo aprobador.
        $this->policy('payment_cancel', ['min_amount' => 500000])
            ->assertOk()
            ->assertJsonPath('data.mode.value', 'none')
            ->assertJsonPath('data.min_amount', '500000.00');

        $this->secondAdmin();

        $this->policy('payment_cancel', ['mode' => 'second_user', 'min_age_days' => 3])
            ->assertOk()
            ->assertJsonPath('data.mode.value', 'second_user')
            ->assertJsonPath('data.min_amount', '500000.00')
            ->assertJsonPath('data.min_age_days', 3)
            ->assertJsonPath('data.approvers_count', 2);

        // Un umbral en null se borra.
        $this->policy('payment_cancel', ['min_amount' => null])->assertOk()->assertJsonPath('data.min_amount', null);
    }

    public function test_a_cancellation_waits_for_another_user_and_is_executed_on_approval(): void
    {
        $approver = $this->secondAdmin();
        $this->policy('payment_cancel', ['mode' => 'second_user'])->assertOk();

        $invoice = $this->issuedInvoice();
        $payment = $this->payment($invoice);

        $approvalId = $this->postJson("/api/payments/{$payment['id']}/cancel", ['reason' => 'Monto mal cargado', 'reason_code' => 'data_entry_error'])
            ->assertStatus(202)
            ->assertJsonPath('data.status.value', 'pending')
            ->assertJsonPath('data.operation.value', 'payment_cancel')
            ->assertJsonPath('data.amount', '100000.00')
            ->assertJsonPath('data.reason_code.value', 'data_entry_error')
            ->assertJsonPath('data.requested_by.id', $this->requester->id)
            ->assertJsonPath('data.document.invoice_id', $invoice['id'])
            ->json('data.id');

        // El pago sigue vigente y muestra la solicitud.
        $this->getJson("/api/payments/{$payment['id']}")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'registered')
            ->assertJsonPath('data.pending_approval.id', $approvalId);

        // Una sola solicitud pendiente por documento.
        $this->postJson("/api/payments/{$payment['id']}/cancel", ['reason' => 'Otra vez'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'OPERATION_APPROVAL_PENDING');

        // Nadie aprueba su propia solicitud.
        $this->postJson("/api/operation-approvals/{$approvalId}/approve")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'OPERATION_APPROVAL_SELF');

        $this->assertSame(1, $approver->notifications()->where('type', 'operation_approval_requested')->count());
        $this->assertSame(0, $this->requester->notifications()->where('type', 'operation_approval_requested')->count());

        $this->as($approver);

        $this->getJson('/api/operation-approvals')->assertOk()->assertJsonPath('data.0.id', $approvalId);

        $this->postJson("/api/operation-approvals/{$approvalId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'approved')
            ->assertJsonPath('data.decided_by.id', $approver->id);

        // La traza del documento queda a nombre del solicitante (P-2).
        $this->getJson("/api/payments/{$payment['id']}")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.cancelled_by', $this->requester->id)
            ->assertJsonPath('data.cancellation_reason', 'Monto mal cargado')
            ->assertJsonPath('data.cancellation_reason_code.value', 'data_entry_error')
            ->assertJsonPath('data.pending_approval', null);

        $this->postJson("/api/operation-approvals/{$approvalId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'OPERATION_APPROVAL_NOT_PENDING');

        $this->assertSame(1, $this->requester->notifications()->where('type', 'operation_approval_decided')->count());
        $this->getJson('/api/operation-approvals')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/operation-approvals?status=all')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_rejected_request_leaves_the_invoice_issued(): void
    {
        $approver = $this->secondAdmin();
        $this->policy('invoice_cancel', ['mode' => 'second_user'])->assertOk();
        $invoice = $this->issuedInvoice();

        $approvalId = $this->postJson("/api/invoices/{$invoice['id']}/cancel", ['reason' => 'Factura duplicada'])
            ->assertStatus(202)
            ->json('data.id');

        $this->as($approver);

        $this->postJson("/api/operation-approvals/{$approvalId}/reject", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['notes']);

        $this->postJson("/api/operation-approvals/{$approvalId}/reject", ['notes' => 'No es un duplicado.'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'rejected')
            ->assertJsonPath('data.decision_notes', 'No es un duplicado.');

        $this->getJson("/api/invoices/{$invoice['id']}")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'issued')
            ->assertJsonPath('data.pending_approval', null);

        // Rechazada, se puede volver a pedir.
        $this->as($this->requester);
        $this->postJson("/api/invoices/{$invoice['id']}/cancel", ['reason' => 'Factura duplicada'])->assertStatus(202);
    }

    public function test_only_the_requester_withdraws_a_request(): void
    {
        $approver = $this->secondAdmin();
        $this->policy('credit_note_cancel', ['mode' => 'second_user'])->assertOk();
        $invoice = $this->issuedInvoice();
        $note = $this->creditNote($invoice);

        $approvalId = $this->postJson("/api/invoices/{$invoice['id']}/credit-notes/{$note['id']}/cancel", ['reason' => 'Mal cargada'])
            ->assertStatus(202)
            ->json('data.id');

        $this->getJson("/api/invoices/{$invoice['id']}/credit-notes/{$note['id']}")
            ->assertOk()
            ->assertJsonPath('data.pending_approval.id', $approvalId);

        $this->as($approver);
        $this->postJson("/api/operation-approvals/{$approvalId}/withdraw")->assertForbidden();

        $this->as($this->requester);
        $this->postJson("/api/operation-approvals/{$approvalId}/withdraw")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'withdrawn');

        $this->as($approver);
        $this->postJson("/api/operation-approvals/{$approvalId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'OPERATION_APPROVAL_NOT_PENDING');

        $this->getJson("/api/invoices/{$invoice['id']}/credit-notes/{$note['id']}")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'registered');
    }

    /**
     * Con umbrales, basta con alcanzar uno (P-1): por debajo de los dos, la anulación se ejecuta al momento.
     */
    public function test_thresholds_by_amount_or_age(): void
    {
        $this->secondAdmin();
        $invoice = $this->issuedInvoice('credit');
        $cancel = fn (array $withholding) => $this->postJson(
            "/api/invoices/{$invoice['id']}/withholdings/{$withholding['id']}/cancel",
            ['reason' => 'Mal cargada']
        );

        $this->policy('withholding_cancel', ['mode' => 'second_user', 'min_amount' => 10001, 'min_age_days' => 5])->assertOk();

        // 10.000 de hoy: no alcanza ninguno de los dos.
        $cancel($this->withholding($invoice))->assertOk()->assertJsonPath('data.status.value', 'cancelled');

        // En el límite del monto.
        $cancel($this->withholding($invoice, ['amount' => 10001]))->assertStatus(202);

        // Por la antigüedad, aunque el monto no alcance: un día antes del límite, no; en el límite, sí.
        $old = $this->withholding($invoice);
        $date = now()->toDateString();

        $this->travel(4)->days();
        $cancel($old)->assertOk();

        $older = $this->withholding($invoice, ['withholding_date' => $date]);
        $this->travel(1)->days();
        $cancel($older)
            ->assertStatus(202)
            ->assertJsonPath('data.document_date', $date);
    }

    public function test_the_approval_fails_if_the_document_changed_and_the_request_stays_pending(): void
    {
        $approver = $this->secondAdmin();
        $this->policy('invoice_cancel', ['mode' => 'second_user'])->assertOk();
        $invoice = $this->issuedInvoice();

        $approvalId = $this->postJson("/api/invoices/{$invoice['id']}/cancel", ['reason' => 'Factura duplicada'])
            ->assertStatus(202)
            ->json('data.id');

        $this->payment($invoice);

        $this->as($approver);
        $this->postJson("/api/operation-approvals/{$approvalId}/approve")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_HAS_PAYMENTS');

        $this->getJson("/api/operation-approvals/{$approvalId}")->assertOk()->assertJsonPath('data.status.value', 'pending');
        $this->getJson("/api/invoices/{$invoice['id']}")->assertOk()->assertJsonPath('data.status.value', 'issued');
        $this->assertSame(0, $this->requester->notifications()->where('type', 'operation_approval_decided')->count());
    }

    public function test_without_another_approver_the_request_is_refused(): void
    {
        $approver = $this->secondAdmin();
        $this->policy('payment_cancel', ['mode' => 'second_user'])->assertOk();
        $invoice = $this->issuedInvoice();
        $payment = $this->payment($invoice);

        $approver->delete();

        $this->postJson("/api/payments/{$payment['id']}/cancel", ['reason' => 'Monto mal cargado'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'OPERATION_APPROVAL_NO_APPROVER');

        $this->getJson("/api/payments/{$payment['id']}")->assertOk()->assertJsonPath('data.status.value', 'registered');
        $this->assertSame(0, OperationApproval::count());
    }

    /**
     * El aprobador lo define el permiso, no el rol: un usuario con el permiso de aprobación cuenta y decide.
     */
    public function test_approvers_are_defined_by_the_permission(): void
    {
        $cashier = $this->actingAsRole('cajero');
        $this->as($this->requester);

        $this->policy('payment_cancel', ['mode' => 'second_user'])->assertStatus(422);

        $cashier->givePermissionTo('payments.approve-cancel');

        $this->policy('payment_cancel', ['mode' => 'second_user'])->assertOk()->assertJsonPath('data.approvers_count', 2);

        $invoice = $this->issuedInvoice();
        $payment = $this->payment($invoice);
        $approvalId = $this->postJson("/api/payments/{$payment['id']}/cancel", ['reason' => 'Monto mal cargado'])
            ->assertStatus(202)
            ->json('data.id');

        $this->assertSame(1, $cashier->notifications()->where('type', 'operation_approval_requested')->count());

        $this->as($cashier);

        // Sin permiso de bandeja ni de configuración.
        $this->getJson('/api/operation-approvals')->assertForbidden();
        $this->getJson('/api/operation-policies')->assertForbidden();

        $this->postJson("/api/operation-approvals/{$approvalId}/approve")->assertOk();
        $this->getJson("/api/payments/{$payment['id']}")->assertOk()->assertJsonPath('data.status.value', 'cancelled');
    }

    public function test_without_the_approve_permission_a_user_cannot_decide(): void
    {
        $this->secondAdmin();
        $this->policy('payment_cancel', ['mode' => 'second_user'])->assertOk();
        $invoice = $this->issuedInvoice();
        $payment = $this->payment($invoice);
        $approvalId = $this->postJson("/api/payments/{$payment['id']}/cancel", ['reason' => 'Monto mal cargado'])
            ->assertStatus(202)
            ->json('data.id');

        $this->actingAsRole('cajero');

        $this->postJson("/api/operation-approvals/{$approvalId}/approve")->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
        $this->postJson("/api/operation-approvals/{$approvalId}/reject", ['notes' => 'No.'])->assertForbidden();
        $this->patchJson('/api/operation-policies/payment_cancel', ['mode' => 'none'])->assertForbidden();
    }

    /**
     * La migración crea los permisos y se los da al administrador de un taller ya creado; `down()` los quita.
     */
    public function test_the_migration_gives_the_permissions_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000081_add_operation_approval_permissions.php');
        $admin = fn () => Role::findByName('administrador', 'api')->fresh()->permissions->pluck('name');

        $migration->down();
        $this->assertFalse(Permission::where('name', 'payments.approve-cancel')->exists());

        $migration->up();
        $migration->up();

        $this->assertTrue($admin()->contains('payments.approve-cancel'));
        $this->assertTrue($admin()->contains('operation-policies.update'));
        $this->assertSame(1, Permission::where('name', 'operation-approvals.index')->count());
        // El permiso de aprobar devoluciones no es de esta migración: lo crea la 000116 (COB-07), y esta no lo toca.
        $this->assertTrue(Permission::where('name', 'client-refunds.approve')->exists());
    }
}
