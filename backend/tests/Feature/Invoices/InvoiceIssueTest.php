<?php

namespace Tests\Feature\Invoices;

use App\Exceptions\InvoiceException;
use App\Models\Invoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class InvoiceIssueTest extends InvoiceTestCase
{
    public function test_issue_assigns_sequential_numbers_from_the_stamp(): void
    {
        $this->actingAsAdmin();

        $this->createStamp()->assertCreated()->assertJsonPath('data.next_invoice_number', '001-001-0000001');

        $first = $this->readyInvoice();
        $second = $this->readyInvoice();

        $this->postJson("/api/invoices/{$first['id']}/issue")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'issued')
            ->assertJsonPath('data.number', '001-001-0000001')
            ->assertJsonPath('data.stamp.stamp_number', '12345678')
            ->assertJsonPath('data.issue_date', now()->toDateString());

        $this->postJson("/api/invoices/{$second['id']}/issue")
            ->assertOk()
            ->assertJsonPath('data.number', '001-001-0000002');

        $this->getJson('/api/invoice-stamps')
            ->assertJsonPath('data.0.next_number', 3);

        $this->postJson("/api/invoices/{$first['id']}/issue")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_NOT_ISSUABLE');
    }

    public function test_issue_requirements(): void
    {
        $this->actingAsAdmin();

        $invoice = $this->generateInvoice($this->completedWorkOrder());
        $issue = "/api/invoices/{$invoice['id']}/issue";

        // Sin timbrado.
        $this->patchJson("/api/invoices/{$invoice['id']}", ['customer_tax_id' => '80012345-6'])->assertOk();
        $this->postJson($issue)->assertStatus(422)->assertJsonPath('error_code', 'INVOICE_STAMP_NOT_AVAILABLE');

        $this->createStamp()->assertCreated();

        // Sin RUC/CI (el cliente de prueba no tiene documento).
        $this->patchJson("/api/invoices/{$invoice['id']}", ['customer_tax_id' => null])->assertOk();
        $this->postJson($issue)->assertStatus(422)->assertJsonPath('error_code', 'INVOICE_CUSTOMER_TAX_ID_REQUIRED');

        // Crédito sin vencimiento o vencido.
        $this->patchJson("/api/invoices/{$invoice['id']}", ['customer_tax_id' => '80012345-6', 'condition' => 'credit'])->assertOk();
        $this->postJson($issue)->assertStatus(422)->assertJsonPath('error_code', 'INVOICE_DUE_DATE_REQUIRED');

        $this->patchJson("/api/invoices/{$invoice['id']}", ['due_date' => now()->subDay()->toDateString()])->assertOk();
        $this->postJson($issue)->assertStatus(422)->assertJsonPath('error_code', 'INVOICE_DUE_DATE_REQUIRED');

        $this->patchJson("/api/invoices/{$invoice['id']}", ['due_date' => now()->addDays(30)->toDateString()])->assertOk();
        $this->postJson($issue)->assertOk()->assertJsonPath('data.condition.value', 'credit');
    }

    public function test_issued_invoice_is_immutable(): void
    {
        $this->actingAsAdmin();

        $this->createStamp()->assertCreated();
        $invoice = $this->readyInvoice();
        $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk();

        $this->patchJson("/api/invoices/{$invoice['id']}", ['customer_name' => 'Otro'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_NOT_EDITABLE');

        $this->patchJson("/api/invoices/{$invoice['id']}/items/{$invoice['items'][0]['id']}", ['discount' => 1])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_NOT_EDITABLE');

        $this->deleteJson("/api/invoices/{$invoice['id']}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_NOT_EDITABLE');

        // También a nivel de modelo.
        try {
            Invoice::findOrFail($invoice['id'])->update(['total' => 1]);
            $this->fail('Se esperaba INVOICE_NOT_EDITABLE.');
        } catch (InvoiceException $e) {
            $this->assertSame('INVOICE_NOT_EDITABLE', $e->getErrorCode());
        }
    }

    public function test_cancellation_frees_the_work_order_without_reusing_the_number(): void
    {
        $this->actingAsAdmin();

        $this->createStamp()->assertCreated();

        $workOrder = $this->completedWorkOrder();
        $invoice = $this->generateInvoice($workOrder);
        $cancel = "/api/invoices/{$invoice['id']}/cancel";

        $this->postJson($cancel, ['reason' => 'Prueba'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_NOT_CANCELLABLE');

        $this->patchJson("/api/invoices/{$invoice['id']}", ['customer_tax_id' => '80012345-6'])->assertOk();
        $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk();

        $this->postJson($cancel, [])->assertStatus(422)->assertJsonValidationErrors(['reason']);

        $this->postJson($cancel, ['reason' => 'RUC del cliente incorrecto'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.number', '001-001-0000001')
            ->assertJsonPath('data.cancellation_reason', 'RUC del cliente incorrecto')
            // SEG-03: el motivo tipificado es opcional.
            ->assertJsonPath('data.cancellation_reason_code', null);

        $this->postJson($cancel, ['reason' => 'Otra vez'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_NOT_CANCELLABLE');

        $this->getJson("/api/work-orders/{$workOrder['id']}")->assertJsonPath('data.invoice', null);

        // Se puede refacturar la OT; el número anulado no se reutiliza.
        $new = $this->generateInvoice($workOrder);
        $this->patchJson("/api/invoices/{$new['id']}", ['customer_tax_id' => '80012345-7'])->assertOk();

        $this->postJson("/api/invoices/{$new['id']}/issue")
            ->assertOk()
            ->assertJsonPath('data.number', '001-001-0000002');
    }

    /**
     * V19: se anula solo en el mes de emisión (hora de Paraguay). El último minuto del mes todavía admite anular; el
     * primero del mes siguiente, no. Instantes absolutos en UTC: Asunción está en UTC-3.
     */
    public function test_cancellation_only_within_the_month_of_issue(): void
    {
        $this->actingAsAdmin();

        $this->travelTo(Carbon::parse('2026-11-30 12:00:00', 'UTC'));
        $this->createStamp()->assertCreated();

        $first = $this->readyInvoice();
        $second = $this->readyInvoice();
        $this->postJson("/api/invoices/{$first['id']}/issue")->assertOk()->assertJsonPath('data.issue_date', '2026-11-30');
        $this->postJson("/api/invoices/{$second['id']}/issue")->assertOk()->assertJsonPath('data.is_cancellable', true);

        // 23:59 del 30 de noviembre en Asunción: todavía es el mes de emisión.
        $this->travelTo(Carbon::parse('2026-12-01 02:59:00', 'UTC'));
        $this->getJson("/api/invoices/{$first['id']}")->assertJsonPath('data.is_cancellable', true);
        $this->postJson("/api/invoices/{$first['id']}/cancel", ['reason' => 'RUC incorrecto'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.is_cancellable', false);

        // 00:00 del 1 de diciembre en Asunción: el mes cerró y corresponde una nota de crédito.
        $this->travelTo(Carbon::parse('2026-12-01 03:00:00', 'UTC'));
        $this->getJson("/api/invoices/{$second['id']}")->assertJsonPath('data.is_cancellable', false);
        $this->postJson("/api/invoices/{$second['id']}/cancel", ['reason' => 'RUC incorrecto'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_CANCELLATION_PERIOD_CLOSED');

        $this->getJson("/api/invoices/{$second['id']}")->assertJsonPath('data.status.value', 'issued');
    }

    public function test_draft_is_not_cancellable(): void
    {
        $this->actingAsAdmin();

        $this->getJson('/api/invoices/'.$this->readyInvoice()['id'])->assertJsonPath('data.is_cancellable', false);
    }

    public function test_stamp_rules(): void
    {
        $this->actingAsAdmin();

        $stamp = $this->createStamp()->assertCreated()->json('data');

        // Solo uno activo por establecimiento y punto.
        $this->createStamp(['stamp_number' => '87654321'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'INVOICE_STAMP_OVERLAP');

        $this->createStamp(['stamp_number' => '1234'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['stamp_number']);

        $this->createStamp(['valid_until' => now()->subYears(2)->toDateString()])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['valid_until']);

        // Otro punto de expedición: dos vigentes → hay que indicar cuál.
        $other = $this->createStamp(['stamp_number' => '87654321', 'expedition_point' => '002'])
            ->assertCreated()
            ->json('data');

        $invoice = $this->readyInvoice();

        $this->postJson("/api/invoices/{$invoice['id']}/issue")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_STAMP_REQUIRED');

        $this->postJson("/api/invoices/{$invoice['id']}/issue", ['invoice_stamp_id' => $other['id']])
            ->assertOk()
            ->assertJsonPath('data.number', '001-002-0000001');

        // Desactivado: ya no se puede usar.
        $this->patchJson("/api/invoice-stamps/{$stamp['id']}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $second = $this->readyInvoice();

        $this->postJson("/api/invoices/{$second['id']}/issue", ['invoice_stamp_id' => $stamp['id']])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_STAMP_NOT_AVAILABLE');
    }

    public function test_expired_and_exhausted_stamps(): void
    {
        $this->actingAsAdmin();

        $expired = $this->createStamp([
            'valid_from' => now()->subYears(2)->toDateString(),
            'valid_until' => now()->subDay()->toDateString(),
        ])->assertCreated()->json('data');

        $invoice = $this->readyInvoice();

        $this->postJson("/api/invoices/{$invoice['id']}/issue")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_STAMP_NOT_AVAILABLE');

        $this->patchJson("/api/invoice-stamps/{$expired['id']}", ['is_active' => false])->assertOk();

        $this->createStamp(['stamp_number' => '87654321', 'next_number' => 9999999])->assertCreated();

        $this->postJson("/api/invoices/{$invoice['id']}/issue")
            ->assertOk()
            ->assertJsonPath('data.number', '001-001-9999999');

        $next = $this->readyInvoice();

        $this->postJson("/api/invoices/{$next['id']}/issue")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_STAMP_EXHAUSTED');
    }

    /**
     * INT-02: un timbrado activo (al crearlo o reactivarlo) arranca después del último número usado en su
     * establecimiento y punto, por cualquier timbrado.
     */
    public function test_a_stamp_cannot_reuse_numbers_issued_in_its_establishment_and_point(): void
    {
        $this->actingAsAdmin();

        $old = $this->createStamp()->assertCreated()->json('data');
        foreach ([$this->readyInvoice(), $this->readyInvoice()] as $invoice) {
            $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk();
        }
        $this->patchJson("/api/invoice-stamps/{$old['id']}", ['is_active' => false])->assertOk();

        $this->createStamp(['stamp_number' => '87654321'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'INVOICE_STAMP_NUMBER_CONFLICT')
            ->assertJsonPath('message', 'El próximo número del timbrado (001-001-0000001) ya se usó: el último número emitido en 001-001 es 001-001-0000002. El próximo número debe ser mayor a 2.');
        $this->createStamp(['stamp_number' => '87654321', 'next_number' => 2])
            ->assertStatus(409)->assertJsonPath('error_code', 'INVOICE_STAMP_NUMBER_CONFLICT');
        // El formulario manda null cuando el campo queda vacío: arranca en 1, como sin el campo.
        $this->createStamp(['stamp_number' => '87654321', 'next_number' => null])
            ->assertStatus(409)->assertJsonPath('error_code', 'INVOICE_STAMP_NUMBER_CONFLICT');

        // Otro punto de expedición no comparte la numeración; un timbrado inactivo no se controla hasta reactivarlo.
        $this->createStamp(['stamp_number' => '87654321', 'expedition_point' => '002', 'next_number' => null, 'is_active' => false])
            ->assertCreated()->assertJsonPath('data.next_invoice_number', '001-002-0000001');
        $inactive = $this->createStamp(['stamp_number' => '11112222', 'is_active' => false])->assertCreated()->json('data');

        $new = $this->createStamp(['stamp_number' => '87654321', 'next_number' => 3])->assertCreated()->json('data');
        $invoice = $this->readyInvoice();
        $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->assertJsonPath('data.number', '001-001-0000003');

        // Reactivar: el inactivo arrancaría en 1; el viejo, en 3, ya usado por el nuevo.
        $this->patchJson("/api/invoice-stamps/{$new['id']}", ['is_active' => false])->assertOk();
        $this->patchJson("/api/invoice-stamps/{$inactive['id']}", ['is_active' => true])
            ->assertStatus(409)->assertJsonPath('error_code', 'INVOICE_STAMP_NUMBER_CONFLICT');
        $this->patchJson("/api/invoice-stamps/{$old['id']}", ['is_active' => true])
            ->assertStatus(409)->assertJsonPath('error_code', 'INVOICE_STAMP_NUMBER_CONFLICT');
        $this->patchJson("/api/invoice-stamps/{$new['id']}", ['is_active' => true])
            ->assertOk()->assertJsonPath('data.next_invoice_number', '001-001-0000004');

        // Un timbrado activo se sigue editando (no se vuelve a controlar).
        $this->patchJson("/api/invoice-stamps/{$new['id']}", ['valid_until' => now()->addYears(2)->toDateString()])->assertOk();
    }

    /**
     * INT-02: si el número igual choca al emitir (datos cargados por fuera), 409 y no 500; el timbrado no avanza.
     */
    public function test_a_number_conflict_on_issue_is_a_409_and_the_stamp_does_not_advance(): void
    {
        $this->actingAsAdmin();

        $stamp = $this->createStamp()->assertCreated()->json('data');
        $first = $this->readyInvoice();
        $this->postJson("/api/invoices/{$first['id']}/issue")->assertOk()->assertJsonPath('data.number', '001-001-0000001');

        DB::table('invoice_stamps')->where('id', $stamp['id'])->update(['next_number' => 1]);

        $second = $this->readyInvoice();
        $this->postJson("/api/invoices/{$second['id']}/issue")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'INVOICE_NUMBER_CONFLICT');

        $this->assertSame(1, (int) DB::table('invoice_stamps')->where('id', $stamp['id'])->value('next_number'));
        $this->assertSame('draft', Invoice::find($second['id'])->status->value);
    }
}
