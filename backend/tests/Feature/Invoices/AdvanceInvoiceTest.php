<?php

namespace Tests\Feature\Invoices;

use App\Models\Client;
use App\Models\ClientCredit;
use App\Models\Invoice;
use App\Models\InvoiceStamp;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\DB;

/**
 * Facturas de anticipo y factura final por la diferencia (COB-08, historial 2.204, reglas 6.54,
 * docs/diseno-cob-saldos.md, reglas 17 a 24). La OT de prueba vende 225.781 con IVA 10 %.
 */
class AdvanceInvoiceTest extends InvoiceTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->actingAsAdmin();
    }

    private function ownerId(array $workOrder): int
    {
        return WorkOrder::with('reception')->findOrFail($workOrder['id'])->reception->client_id;
    }

    private function advance(array $workOrder, int $amount, array $extra = [])
    {
        return $this->postJson("/api/work-orders/{$workOrder['id']}/advance-invoices", [
            'client_id' => $this->ownerId($workOrder),
            'amount' => $amount,
            ...$extra,
        ]);
    }

    private function issue(array $invoice): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $this->patchJson("/api/invoices/{$invoice['id']}", ['customer_tax_id' => '80012345-6'])->assertOk();

        return $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    }

    private function pay(array $invoice, int $amount)
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/payments", [
            'amount' => $amount, 'method' => 'transfer', 'reference' => 'TRF-1', 'bank' => 'Banco', 'payment_date' => today()->toDateString(),
        ]);
    }

    private function creditNote(array $invoice, int $amount)
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/credit-notes", [
            'number' => '001-001-'.self::uniqueDigits(7),
            'stamp_number' => '12345678',
            'issue_date' => today()->toDateString(),
            'reason' => 'El cliente pidió bajar el anticipo.',
            'reason_code' => 'discount',
            'items' => [['invoice_item_id' => $invoice['items'][0]['id'], 'amount' => $amount]],
        ]);
    }

    private function money(mixed $value): int
    {
        return (int) round((float) $value);
    }

    public function test_the_final_invoice_goes_for_the_difference_and_locks_the_advance(): void
    {
        $workOrder = $this->completedWorkOrder();

        $draft = $this->advance($workOrder, 110000)->assertCreated()->json('data');
        $this->assertSame('advance', $draft['kind']['value']);
        $this->assertSame('draft', $draft['status']['value']);
        $this->assertSame('Anticipo '.$workOrder['code'], $draft['items'][0]['description']);
        $this->assertSame(110000, $this->money($draft['totals']['total']));
        $this->assertSame(10000, $this->money($draft['totals']['iva_10']));
        $this->assertSame('cash', $draft['condition']['value']);

        // Un anticipo en borrador frena la factura final (P-3).
        $this->postJson("/api/work-orders/{$workOrder['id']}/invoice")->assertStatus(409)->assertJsonPath('error_code', 'ADVANCE_INVOICE_DRAFT');

        // Emitido y sin cobrar: se descuenta igual (P-3); lo que falta se sigue debiendo en el anticipo.
        $advance = $this->issue($draft);

        // La de anticipo no cuenta como la factura de la OT (regla 18).
        $final = $this->generateInvoice($workOrder);
        $line = collect($final['items'])->firstWhere('advance_invoice.id', $advance['id']);
        $this->assertSame("Anticipo, factura {$advance['number']}", $line['description']);
        $this->assertSame($advance['number'], $line['advance_invoice']['number']);
        $this->assertSame(-110000, $this->money($line['total']));
        $this->assertSame('10', (string) $line['tax_rate']['value']);
        $this->assertSame(115781, $this->money($final['totals']['total']));
        $this->assertSame(115781, $this->money($final['totals']['taxed_10']));
        $this->assertSame(10526, $this->money($final['totals']['iva_10']));
        $this->assertSame('standard', $final['kind']['value']);

        // La línea del anticipo no se edita.
        $this->patchJson("/api/invoices/{$final['id']}/items/{$line['id']}", ['description' => 'Otra'])
            ->assertUnprocessable()->assertJsonPath('error_code', 'ADVANCE_LINE_NOT_EDITABLE');

        // Ya facturada para el dueño: no admite otro anticipo (regla 17).
        $this->advance($workOrder, 5000)->assertUnprocessable()->assertJsonPath('error_code', 'ADVANCE_INVOICE_NOT_ALLOWED');
        $this->getJson("/api/work-orders/{$workOrder['id']}")->assertOk()->assertJsonPath('data.advance_clients', []);

        // Descontado en una factura final vigente: no recibe notas ni se anula (regla 21), aunque la final sea borrador.
        $this->creditNote($advance, 10000)->assertStatus(409)->assertJsonPath('error_code', 'ADVANCE_ALREADY_DEDUCTED');
        $this->postJson("/api/invoices/{$advance['id']}/cancel", ['reason' => 'Error de carga'])
            ->assertStatus(409)->assertJsonPath('error_code', 'ADVANCE_ALREADY_DEDUCTED');

        $shown = $this->getJson("/api/invoices/{$advance['id']}")->assertOk()->json('data');
        $this->assertSame($final['id'], $shown['deducted_in']['id']);
        $this->assertSame(110000, $this->money($shown['payment_summary']['balance']));

        // La OT: `invoice` e `invoices` son la final; los anticipos van aparte con su descuento.
        $order = $this->getJson("/api/work-orders/{$workOrder['id']}")->assertOk()->json('data');
        $this->assertSame($final['id'], $order['invoice']['id']);
        $this->assertSame([$final['id']], array_column($order['invoices'], 'id'));
        $this->assertSame($advance['id'], $order['advance_invoices'][0]['id']);
        $this->assertSame($final['id'], $order['advance_invoices'][0]['deducted_in']['id']);

        // Lista de anticipos (regla 24).
        $list = $this->getJson('/api/advance-invoices?deducted=true')->assertOk()->json('data');
        $this->assertSame([$advance['id']], array_column($list, 'id'));
        $this->assertSame($workOrder['code'], $list[0]['work_order']['code']);
        $this->assertNull($list[0]['age_days']);
        $this->assertSame([], $this->getJson('/api/advance-invoices?deducted=false')->assertOk()->json('data'));

        // Eliminar la final en borrador libera el anticipo.
        $this->deleteJson("/api/invoices/{$final['id']}")->assertOk();
        $this->assertNull($this->getJson("/api/invoices/{$advance['id']}")->json('data.deducted_in'));
        $this->assertSame(0, $this->getJson('/api/advance-invoices?deducted=false')->json('data.0.age_days'));
    }

    public function test_advances_cannot_exceed_the_final_invoice_by_tax_rate(): void
    {
        $workOrder = $this->completedWorkOrder();

        // Un anticipo al 5 % no tiene contra qué descontarse: la final es toda al 10 %.
        $five = $this->issue($this->advance($workOrder, 21000, ['tax_rate' => 5])->assertCreated()->json('data'));
        $this->assertSame(1000, $this->money($five['totals']['iva_5']));
        $this->postJson("/api/work-orders/{$workOrder['id']}/invoice")->assertUnprocessable()->assertJsonPath('error_code', 'ADVANCE_EXCEEDS_INVOICE');

        // Acreditado entero, ya no se descuenta.
        $this->creditNote($five, 21000)->assertCreated();

        // Uno al 10 % que supera la venta: tampoco (regla 20).
        $big = $this->issue($this->advance($workOrder, 300000)->assertCreated()->json('data'));
        $response = $this->postJson("/api/work-orders/{$workOrder['id']}/invoice")->assertUnprocessable()->assertJsonPath('error_code', 'ADVANCE_EXCEEDS_INVOICE');
        $this->assertStringContainsString('74.219', $response->json('message'));

        // La nota de crédito por lo que sobra (sin cobrar, no nace saldo a favor) deja descontar el resto.
        $this->creditNote($big, 100000)->assertCreated();
        $this->assertSame(0, ClientCredit::count());

        $final = $this->generateInvoice($workOrder);
        $lines = collect($final['items'])->whereNotNull('advance_invoice');
        $this->assertCount(1, $lines);
        $this->assertSame(-200000, $this->money($lines->first()['total']));
        $this->assertSame(25781, $this->money($final['totals']['total']));
        $this->assertSame(0, $this->money($final['totals']['taxed_5']));
    }

    public function test_the_tax_rate_of_a_draft_advance_keeps_the_amount(): void
    {
        $workOrder = $this->completedWorkOrder();
        $draft = $this->advance($workOrder, 110000, ['description' => 'Seña para repuestos'])->assertCreated()->json('data');
        $this->assertSame('Seña para repuestos', $draft['items'][0]['description']);

        $updated = $this->patchJson("/api/invoices/{$draft['id']}/items/{$draft['items'][0]['id']}", ['tax_rate' => 5])->assertOk()->json('data');

        $this->assertSame(110000, $this->money($updated['totals']['total']));
        $this->assertSame(110000, $this->money($updated['totals']['taxed_5']));
        $this->assertSame(0, $this->money($updated['totals']['taxed_10']));
        $this->assertSame('104761.90', $updated['items'][0]['base_unit_price']);
    }

    public function test_a_credit_from_an_advance_is_bound_to_its_work_order(): void
    {
        $workOrder = $this->completedWorkOrder();
        $advance = $this->issue($this->advance($workOrder, 110000)->assertCreated()->json('data'));
        $this->pay($advance, 110000)->assertCreated();

        // La OT se cancela del lado del cliente: el anticipo cobrado se acredita y nace un saldo a favor de la OT (regla 23).
        $this->creditNote($advance, 110000)->assertCreated();
        $credit = ClientCredit::sole();
        $this->assertSame($workOrder['id'], $credit->work_order_id);

        // Otra factura del mismo cliente, de otra OT: no admite el saldo (regla 6, C1-D03).
        $other = $this->issue($this->generateInvoice($this->completedWorkOrder()));
        DB::table('invoices')->where('id', $other['id'])->update(['client_id' => $credit->client_id]);
        $this->postJson("/api/client-credits/{$credit->id}/applications", ['invoice_id' => $other['id'], 'amount' => 1000])
            ->assertUnprocessable()->assertJsonPath('error_code', 'CLIENT_CREDIT_OTHER_OPERATION');

        // La final de la misma OT: sin descuento (el anticipo quedó en cero) y sí admite el saldo.
        $final = $this->issue($this->generateInvoice($workOrder));
        $this->assertSame(225781, $this->money($final['totals']['total']));
        $this->assertSame([], collect($final['items'])->whereNotNull('advance_invoice')->all());
        $this->postJson("/api/client-credits/{$credit->id}/applications", ['invoice_id' => $final['id'], 'amount' => 110000])->assertCreated();
        $this->assertSame('115781.00', Invoice::findOrFail($final['id'])->balance());
    }

    public function test_advance_rules_and_permissions(): void
    {
        $workOrder = $this->completedWorkOrder();

        // Solo el dueño (sin siniestro); campos obligatorios.
        $this->postJson("/api/work-orders/{$workOrder['id']}/advance-invoices", ['client_id' => Client::create(['document_number' => 'QA-ADV-'.self::uniqueDigits(), 'first_name' => 'Otro', 'last_name' => 'Cliente', 'phone' => '0981000000', 'email' => 'qa-adv@example.com'])->id, 'amount' => 1000])
            ->assertUnprocessable()->assertJsonPath('error_code', 'ADVANCE_INVOICE_NOT_ALLOWED');
        $this->postJson("/api/work-orders/{$workOrder['id']}/advance-invoices", ['tax_rate' => 7])
            ->assertUnprocessable()->assertJsonValidationErrors(['client_id', 'amount', 'tax_rate']);

        // OT cancelada: no admite anticipos.
        $cancelled = WorkOrder::findOrFail($workOrder['id']);
        DB::table('work_orders')->where('id', $cancelled->id)->update(['status' => 'cancelled']);
        $this->advance($workOrder, 1000)->assertUnprocessable()->assertJsonPath('error_code', 'ADVANCE_INVOICE_NOT_ALLOWED');
        DB::table('work_orders')->where('id', $cancelled->id)->update(['status' => 'completed']);

        // El cajero factura anticipos y ve la lista; la recepción consulta facturas, pero no las genera.
        $this->actingAsRole('cajero');
        $this->advance($workOrder, 1000)->assertCreated();
        $this->getJson('/api/advance-invoices')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->assertNotEmpty($this->getJson("/api/work-orders/{$workOrder['id']}")->json('data.advance_clients'));

        $this->actingAsRole('recepcionista');
        $this->advance($workOrder, 1000)->assertForbidden();
        $this->getJson('/api/advance-invoices')->assertOk();
        $this->assertNull($this->getJson("/api/work-orders/{$workOrder['id']}")->json('data.advance_clients'));
    }
}
