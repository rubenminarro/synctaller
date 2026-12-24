<?php

namespace Tests\Feature\Invoices;

use App\Models\Client;
use App\Models\Invoice;
use App\Services\CollectionService;
use App\Services\FinancialLedgerQuery;
use App\Services\ReportService;
use Illuminate\Support\Facades\DB;

/**
 * Facturas con saldo elegidas en SQL (R-5, docs/diseno-r5.md): `Invoice::outstanding()` trae las mismas facturas y los
 * mismos importes que `Invoice::balance()`, la única fórmula, con cada documento que la forma, vigente y anulado.
 */
class OutstandingInvoicesTest extends InvoiceTestCase
{
    private const TOTAL = 1000;

    private int $sequence = 0;

    private array $template;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
        $this->createStamp()->assertCreated();
        $id = $this->readyInvoice()['id'];
        $this->postJson("/api/invoices/{$id}/issue")->assertOk();
        $this->template = (array) DB::table('invoices')->find($id);
        DB::table('invoices')->where('id', $id)->update(['total' => self::TOTAL]);
    }

    /**
     * Copia de la factura emitida, con otro número: evita armar una OT por caso.
     */
    private function invoice(array $overrides = []): int
    {
        return DB::table('invoices')->insertGetId([
            ...$this->template, 'id' => null, 'number' => sprintf('001-009-%07d', ++$this->sequence), 'total' => self::TOTAL, ...$overrides,
        ]);
    }

    private function document(string $table, array $columns, bool $cancelled): int
    {
        return DB::table($table)->insertGetId([
            ...$columns,
            'status' => $cancelled ? 'cancelled' : 'registered',
            'cancelled_at' => $cancelled ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function payment(int $invoiceId, string $amount, bool $cancelled = false): void
    {
        $this->document('payments', ['invoice_id' => $invoiceId, 'amount' => $amount, 'method' => 'cash', 'payment_date' => today(), 'created_by' => $this->template['created_by']], $cancelled);
    }

    private function creditNote(int $invoiceId, string $total, bool $cancelled = false): void
    {
        $this->document('invoice_credit_notes', [
            'invoice_id' => $invoiceId, 'total' => $total, 'number' => sprintf('002-001-%07d', ++$this->sequence), 'stamp_number' => '12345678',
            'issue_date' => today(), 'reason' => 'Descuento', 'registered_by' => $this->template['created_by'],
        ], $cancelled);
    }

    private function withholding(int $invoiceId, string $amount, bool $cancelled = false): void
    {
        $this->document('invoice_withholdings', [
            'invoice_id' => $invoiceId, 'amount' => $amount, 'tax' => 'vat', 'certificate_number' => 'R-'.++$this->sequence,
            'certificate_stamp_number' => '17654321', 'withholding_date' => today(), 'registered_by' => $this->template['created_by'],
        ], $cancelled);
    }

    private function credit(?int $sourceInvoiceId, string $amount, bool $cancelled = false): int
    {
        return $this->document('client_credits', [
            'code' => 'SAF-T'.++$this->sequence, 'client_id' => $this->template['client_id'], 'origin' => 'credit_note', 'source_invoice_id' => $sourceInvoiceId,
            'credit_date' => today(), 'amount' => $amount, 'created_by' => $this->template['created_by'],
        ], $cancelled);
    }

    private function application(int $invoiceId, string $amount, bool $cancelled = false): void
    {
        $this->document('client_credit_applications', [
            'code' => 'APL-T'.++$this->sequence, 'client_credit_id' => $this->credit(null, $amount), 'invoice_id' => $invoiceId,
            'application_date' => today(), 'amount' => $amount, 'created_by' => $this->template['created_by'],
        ], $cancelled);
    }

    /**
     * Una factura por caso de la fórmula: cada documento vigente y anulado, saldadas justas y combinadas.
     */
    private function loadCases(): void
    {
        $this->payment($this->invoice(), '400.00');
        $this->payment($this->invoice(), '1000.00');
        $this->payment($this->invoice(), '1000.00', cancelled: true);
        $this->creditNote($this->invoice(), '1000.00');
        $this->creditNote($this->invoice(), '1000.00', cancelled: true);
        $this->withholding($this->invoice(), '1000.00');
        $this->withholding($this->invoice(), '1000.00', cancelled: true);
        $this->application($this->invoice(), '1000.00');
        $this->application($this->invoice(), '1000.00', cancelled: true);

        // Cobrada entera y con una nota que pasó a saldo a favor: queda en cero. Con el saldo a favor de más, tiene saldo.
        foreach (['300.00', '350.00'] as $credited) {
            $id = $this->invoice();
            $this->payment($id, '1000.00');
            $this->creditNote($id, '300.00');
            $this->credit($id, $credited);
            $this->credit($id, '90.00', cancelled: true);
        }

        // Varios documentos de cada tipo: un JOIN sin agrupar los multiplicaría.
        $id = $this->invoice();

        foreach (['100.10', '100.20'] as $amount) {
            $this->payment($id, $amount);
            $this->creditNote($id, $amount);
            $this->withholding($id, $amount);
            $this->application($id, $amount);
        }

        // Decimales que en punto flotante no suman exacto: 0,10 + 0,20 deja la factura saldada.
        $id = $this->invoice(['total' => '0.30']);
        $this->payment($id, '0.10');
        $this->payment($id, '0.20');

        // Ni borradores ni anuladas.
        $this->invoice(['status' => 'draft', 'number' => null]);
        $this->invoice(['status' => 'cancelled', 'cancelled_at' => now()]);
    }

    /**
     * Los saldos por la única fórmula, factura por factura y sin nada precargado.
     *
     * @return array<int, string>
     */
    private function expected(?int $clientId = null): array
    {
        return Invoice::where('status', 'issued')
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->orderBy('id')->get()
            ->mapWithKeys(fn (Invoice $invoice) => [$invoice->id => $invoice->balance()])
            ->filter(fn (string $balance) => bccomp($balance, '0', 2) > 0)
            ->all();
    }

    public function test_the_query_returns_the_invoices_and_amounts_of_the_balance_formula(): void
    {
        $this->loadCases();
        $other = DB::table('clients')->insertGetId([...(array) DB::table('clients')->find($this->template['client_id']), 'id' => null, 'document_number' => '4999999', 'email' => 'otro@example.test']);
        $this->payment($this->invoice(['client_id' => $other]), '250.00');

        $balances = fn (?int $clientId = null) => Invoice::outstanding($clientId)->orderBy('id')->get()
            ->mapWithKeys(fn (Invoice $invoice) => [$invoice->id => $invoice->balance()])->all();

        $expected = $this->expected();
        // La de la factura original, 8 casos con saldo y la del otro cliente.
        $this->assertCount(9, $expected);
        $this->assertSame($expected, $balances());
        $this->assertSame($this->expected($this->template['client_id']), $balances($this->template['client_id']));
        $this->assertSame(['750.00'], array_values($balances($other)));

        $total = array_reduce($expected, fn (string $sum, string $balance) => bcadd($sum, $balance, 2), '0.00');
        $reports = app(ReportService::class);
        $this->assertSame($total, $reports->receivables()['totals']['balance']);
        $this->assertSame($total, $reports->dashboard(['sales'])['sales']['receivables']);
        $this->assertSame($total, $reports->clients(now()->startOfMonth(), now()->endOfMonth())['receivables']['total']);
        $this->assertSame('750.00', app(CollectionService::class)->clientBalance($other));
    }

    public function test_the_ledger_lists_every_document_and_its_cancellation(): void
    {
        $this->loadCases();
        $client = Client::findOrFail($this->template['client_id']);
        $ledger = app(FinancialLedgerQuery::class)->forClient($client);
        $movements = collect($ledger['movements']);

        $this->assertEqualsCanonicalizing([
            'invoice', 'invoice_cancellation', 'payment', 'payment_cancellation', 'credit_note', 'credit_note_cancellation', 'withholding',
            'withholding_cancellation', 'client_credit', 'client_credit_cancellation', 'credit_application', 'credit_application_cancellation',
        ], $movements->pluck('type')->unique()->values()->all());
        $sum = Invoice::where('status', 'issued')->where('client_id', $client->id)->get()
            ->reduce(fn (string $sum, Invoice $invoice) => bcadd($sum, $invoice->balance(), 2), '0.00');
        $this->assertSame($sum, $ledger['closing_balance']);
        $this->assertSame([today()->toDateString()], $movements->pluck('date')->unique()->values()->all());

        $application = DB::table('client_credit_applications')->where('status', 'cancelled')->first();
        $credit = DB::table('client_credits')->where('id', $application->client_credit_id)->value('code');
        $number = DB::table('invoices')->where('id', $application->invoice_id)->value('number');
        $rows = $movements->where('document_number', $application->code)->values();
        $this->assertSame("Aplicación del saldo a favor {$credit} a la factura {$number}", $rows[0]['description']);
        $this->assertSame('1000.00', $rows[0]['credit']);
        $this->assertSame("Anulación de la aplicación {$application->code} a la factura {$number}", $rows[1]['description']);
        $this->assertSame('1000.00', $rows[1]['debit']);
    }

    public function test_settled_invoices_are_not_loaded_and_the_queries_do_not_grow(): void
    {
        $queries = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(ReportService::class)->receivables();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->invoice();
        $before = $queries();
        $this->loadCases();
        $loaded = 0;
        Invoice::retrieved(function () use (&$loaded) {
            $loaded++;
        });

        $this->assertSame($before, $queries());
        $this->assertSame(count($this->expected()), Invoice::outstanding()->count());

        $loaded = 0;
        app(ReportService::class)->receivables();
        $this->assertSame(Invoice::outstanding()->count(), $loaded);
    }
}
