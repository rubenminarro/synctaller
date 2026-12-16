<?php

namespace Tests\Feature\Invoices;

use App\Models\Client;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\InvoiceStamp;
use App\Services\FinancialLedgerQuery;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Claims\ClaimTestCase;

/**
 * Movimientos financieros de un cliente (FAC-07, historial 2.167): el saldo a hoy cuadra con la suma de
 * `Invoice::balance()`, los anulados suman un contramovimiento en la fecha de la anulación, cada movimiento va con la
 * fecha de su documento y un período empieza con su saldo anterior. Solo lectura.
 */
class FinancialLedgerQueryTest extends ClaimTestCase
{
    private function ledger(int $clientId, ?string $from = null, ?string $to = null): array
    {
        return app(FinancialLedgerQuery::class)->forClient(
            Client::findOrFail($clientId),
            $from ? now()->parse($from) : null,
            $to ? now()->parse($to) : null,
        );
    }

    /**
     * Borrador listo para emitir del cliente indicado (o del suyo), a crédito si se pide.
     */
    private function draftFor(?int $clientId = null, bool $credit = false): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $invoice = $this->readyInvoice();

        if ($clientId !== null) {
            // El cliente de la factura sale de la recepción; para juntar varias en un cliente se cambia en el borrador.
            DB::table('invoices')->where('id', $invoice['id'])->update(['client_id' => $clientId]);
        }

        if ($credit) {
            $this->patchJson("/api/invoices/{$invoice['id']}", ['condition' => 'credit', 'due_date' => now()->addDays(30)->toDateString()])->assertOk();
        }

        return $invoice;
    }

    private function issue(array $draft): array
    {
        return $this->postJson("/api/invoices/{$draft['id']}/issue")->assertOk()->json('data');
    }

    private function pay(array $invoice, int $amount): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/payments", ['amount' => $amount, 'method' => 'cash'])->assertCreated()->json('data');
    }

    private function creditNote(array $invoice, int $amount): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/credit-notes", [
            'number' => '001-001-'.random_int(1000000, 9999999),
            'stamp_number' => '12345678',
            'issue_date' => now()->toDateString(),
            'reason' => 'Descuento acordado.',
            'reason_code' => 'discount',
            'items' => [['invoice_item_id' => $this->item($invoice, 'Cambio de embrague')['id'], 'amount' => $amount]],
        ])->assertCreated()->json('data');
    }

    private function withhold(array $invoice, int $amount): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/withholdings", [
            'tax' => 'vat',
            'amount' => $amount,
            'certificate_number' => '001-001-'.random_int(1000000, 9999999),
            'certificate_stamp_number' => '17654321',
            'withholding_date' => now()->toDateString(),
        ])->assertCreated()->json('data');
    }

    /**
     * Suma de los saldos de las facturas emitidas del cliente: lo que tiene que dar el saldo final a hoy.
     */
    private function sumOfBalances(int $clientId): string
    {
        return Invoice::where('client_id', $clientId)->where('status', 'issued')->get()
            ->reduce(fn (string $sum, Invoice $invoice) => bcadd($sum, $invoice->balance(), 2), '0.00');
    }

    public function test_the_ledger_matches_the_sum_of_balances_and_reverses_cancellations(): void
    {
        $this->actingAsAdmin();

        // Contado, sin cobrar.
        $cash = $this->issue($this->draftFor());
        $clientId = $cash['client_id'];

        // Crédito: pago anulado, pago parcial, nota de crédito anulada, nota vigente y retención.
        $credit = $this->issue($this->draftFor($clientId, credit: true));
        $cancelledPayment = $this->pay($credit, 30000);
        $this->postJson("/api/payments/{$cancelledPayment['id']}/cancel", ['reason' => 'Monto mal cargado'])->assertOk();
        $this->pay($credit, 50000);
        $cancelledNote = $this->creditNote($credit, 5000);
        $this->postJson("/api/invoices/{$credit['id']}/credit-notes/{$cancelledNote['id']}/cancel", ['reason' => 'Cargada dos veces'])->assertOk();
        $note = $this->creditNote($credit, 10000);
        $this->withhold($credit, 2000);

        // Emitida y anulada: su movimiento y el de la anulación se compensan.
        $annulled = $this->issue($this->draftFor($clientId));
        $this->postJson("/api/invoices/{$annulled['id']}/cancel", ['reason' => 'Emitida por error'])->assertOk();

        // Un borrador del mismo cliente no cuenta, ni otro cliente con su pago.
        $this->draftFor($clientId);
        $other = $this->issue($this->draftFor());
        $this->pay($other, 12345);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $ledger = $this->ledger($clientId);
        $this->assertEmpty(array_filter($queries, fn (string $sql) => preg_match('/^\s*(insert|update|delete)/i', $sql)), 'La consulta no escribe');

        $this->assertSame('0.00', $ledger['opening_balance']);
        $this->assertSame($this->sumOfBalances($clientId), $ledger['closing_balance']);
        $this->assertSame(bcsub($ledger['total_debit'], $ledger['total_credit'], 2), $ledger['closing_balance']);
        $this->assertSame(
            bcadd(Invoice::findOrFail($cash['id'])->balance(), Invoice::findOrFail($credit['id'])->balance(), 2),
            $ledger['closing_balance']
        );

        $types = collect($ledger['movements'])->pluck('type')->all();
        $this->assertSame([
            'invoice', 'invoice', 'invoice',
            'credit_note', 'credit_note',
            'withholding',
            'payment', 'payment',
            'payment_cancellation', 'credit_note_cancellation', 'invoice_cancellation',
        ], $types);

        $this->assertSame([$cash['id'], $credit['id'], $annulled['id']], array_slice(collect($ledger['movements'])->pluck('invoice_id')->all(), 0, 3));
        $this->assertNotContains($other['id'], collect($ledger['movements'])->pluck('invoice_id'));

        // Cada movimiento: debe o haber, descripción en español y saldo acumulado.
        $first = $ledger['movements'][0];
        $this->assertSame(now()->toDateString(), $first['date']);
        $this->assertSame("Factura {$cash['number']}", $first['description']);
        $this->assertSame($cash['totals']['total'], $first['debit']);
        $this->assertSame('0.00', $first['credit']);
        $this->assertSame($cash['totals']['total'], $first['balance']);

        $byType = collect($ledger['movements'])->groupBy('type');
        $this->assertSame("Nota de crédito {$note['number']} de la factura {$credit['number']}", $byType['credit_note'][1]['description']);
        $this->assertSame('10000.00', $byType['credit_note'][1]['credit']);
        $this->assertSame("Anulación de la factura {$annulled['number']}", $byType['invoice_cancellation'][0]['description']);
        $this->assertSame($annulled['totals']['total'], $byType['invoice_cancellation'][0]['credit']);
        $this->assertSame('30000.00', $byType['payment_cancellation'][0]['debit']);
        $this->assertStringStartsWith('Pago REC-', $byType['payment'][0]['description']);
        $this->assertStringContainsString(' en efectivo de la factura ', $byType['payment'][0]['description']);
        $this->assertSame(end($ledger['movements'])['balance'], $ledger['closing_balance']);
    }

    public function test_a_period_starts_with_its_opening_balance_and_uses_document_dates(): void
    {
        $this->actingAsAdmin();

        $invoice = $this->issue($this->draftFor(credit: true));
        $clientId = $invoice['client_id'];
        $early = $this->pay($invoice, 40000);
        $late = $this->pay($invoice, 25000);
        $note = $this->creditNote($invoice, 10000);
        $this->postJson("/api/payments/{$late['id']}/cancel", ['reason' => 'Cheque rechazado'])->assertOk();

        // Fechas de los documentos: factura hace 60 días, primer pago hace 40, segundo pago hace 20, la nota (emitida
        // hace 15, registrada hoy) y la anulación del segundo pago hace 5.
        DB::table('invoices')->where('id', $invoice['id'])->update(['issue_date' => now()->subDays(60)->toDateString()]);
        DB::table('payments')->where('id', $early['id'])->update(['payment_date' => now()->subDays(40)->toDateString()]);
        DB::table('payments')->where('id', $late['id'])->update(['payment_date' => now()->subDays(20)->toDateString(), 'cancelled_at' => now()->subDays(5)]);
        DB::table('invoice_credit_notes')->where('id', $note['id'])->update(['issue_date' => now()->subDays(15)->toDateString()]);

        $total = $invoice['totals']['total'];
        $ledger = $this->ledger($clientId, now()->subDays(30)->toDateString(), now()->subDays(10)->toDateString());

        // Antes del período: la factura menos el primer pago.
        $this->assertSame(bcsub($total, '40000', 2), $ledger['opening_balance']);
        $this->assertSame(now()->subDays(30)->toDateString(), $ledger['from']);
        $this->assertSame(now()->subDays(10)->toDateString(), $ledger['to']);

        // En el período: el segundo pago y la nota, por fecha del documento; la anulación (hace 5 días) queda afuera.
        $this->assertSame(['payment', 'credit_note'], collect($ledger['movements'])->pluck('type')->all());
        $this->assertSame([now()->subDays(20)->toDateString(), now()->subDays(15)->toDateString()], collect($ledger['movements'])->pluck('date')->all());
        $this->assertSame('0.00', $ledger['total_debit']);
        $this->assertSame('35000.00', $ledger['total_credit']);
        $this->assertSame(bcsub($total, '75000', 2), $ledger['closing_balance']);

        // Desde la anulación: el contramovimiento devuelve el segundo pago.
        $after = $this->ledger($clientId, now()->subDays(9)->toDateString());
        $this->assertSame(bcsub($total, '75000', 2), $after['opening_balance']);
        $this->assertSame(['payment_cancellation'], collect($after['movements'])->pluck('type')->all());
        $this->assertSame(now()->subDays(5)->toDateString(), $after['movements'][0]['date']);
        $this->assertSame($this->sumOfBalances($clientId), $after['closing_balance']);

        // Sin fechas, todo: termina en el mismo saldo.
        $this->assertSame($this->sumOfBalances($clientId), $this->ledger($clientId)['closing_balance']);
    }

    public function test_an_insurer_is_queried_by_its_client(): void
    {
        $this->actingAsAdmin();
        $this->createStamp()->assertCreated();

        [$workOrder, , $claim] = $this->completedClaimWorkOrder();
        $allocation = $this->postJson($this->url($workOrder))->assertCreated()->json('data');
        $this->postJson($this->url($workOrder, $allocation['id'], 'confirm'))->assertOk();
        $insurerClientId = Insurer::findOrFail($claim->insurer_id)->client_id;

        $draft = $this->postJson($this->url($workOrder, $allocation['id'], 'invoices'), ['client_id' => $insurerClientId])->assertCreated()->json('data');
        $invoice = $this->issue($draft);
        $this->withhold($invoice, 18000);
        $this->pay($invoice, 1000000);

        $ledger = $this->ledger($insurerClientId);

        $this->assertSame(['invoice', 'withholding', 'payment'], collect($ledger['movements'])->pluck('type')->all());
        $this->assertSame('1980000.00', $ledger['total_debit']);
        $this->assertSame('1018000.00', $ledger['total_credit']);
        $this->assertSame('962000.00', $ledger['closing_balance']);
        $this->assertSame($this->sumOfBalances($insurerClientId), $ledger['closing_balance']);
    }

    public function test_a_client_without_documents_has_an_empty_ledger(): void
    {
        $client = Client::create(['document_number' => 'QA-LEDGER', 'first_name' => 'Sin', 'last_name' => 'Movimientos', 'phone' => '0981000000', 'email' => 'qa-ledger@example.com']);

        $ledger = $this->ledger($client->id, now()->subMonth()->toDateString());

        $this->assertSame([], $ledger['movements']);
        $this->assertSame('0.00', $ledger['opening_balance']);
        $this->assertSame('0.00', $ledger['closing_balance']);
        $this->assertSame('0.00', $ledger['total_debit']);
        $this->assertNull($ledger['to']);
    }
}
