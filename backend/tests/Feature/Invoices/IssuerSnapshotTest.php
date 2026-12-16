<?php

namespace Tests\Feature\Invoices;

use App\Models\Invoice;
use App\Models\InvoiceCreditNote;
use App\Models\InvoiceStamp;
use App\Support\IssuerSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Copia de los datos del emisor (FAC-01, historial 2.162): la factura copia al emitirse los datos del taller y el
 * inicio de vigencia del timbrado; la nota de crédito, RUC y razón social al registrarse (N-2). Un cambio posterior
 * en la configuración del taller no altera lo emitido. Los documentos anteriores quedan sin copia (D-06), marcados y
 * en el reporte; su PDF muestra los datos actuales con una leyenda (D-06b).
 */
class IssuerSnapshotTest extends InvoiceTestCase
{
    private const WORKSHOP = [
        'company_name' => 'Taller Centro',
        'company_legal_name' => 'Taller Centro S.A.',
        'company_tax_id' => '80000001-1',
        'company_activity' => 'Reparación de automotores',
        'company_address' => 'Av. España 123',
        'company_city' => 'Asunción',
        'company_phone' => '021 123 456',
        'company_email' => 'taller@example.com',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
    }

    private function workshop(array $data): void
    {
        $this->patchJson('/api/system-settings/workshop', $data)->assertOk();
    }

    private function issuedInvoice(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $invoice = $this->readyInvoice();

        return $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    }

    private function creditNote(array $invoice): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/credit-notes", [
            'number' => '001-001-'.random_int(1000000, 9999999),
            'stamp_number' => '12345678',
            'issue_date' => now()->toDateString(),
            'reason' => 'Descuento posterior.',
            'reason_code' => 'discount',
            'items' => [['invoice_item_id' => $this->item($invoice, 'Tornillos')['id'], 'amount' => 1000]],
        ])->assertCreated()->json('data');
    }

    /**
     * Datos que recibe la vista del PDF de la factura.
     *
     * @return array<string, mixed>
     */
    private function pdfData(int $invoiceId): array
    {
        $data = null;
        View::composer('pdf.invoice', function ($view) use (&$data) {
            $data = $view->getData();
        });

        $this->get("/api/invoices/{$invoiceId}/pdf")->assertOk();

        return $data;
    }

    /**
     * Mismas claves y valores, con sus tipos. MySQL guarda las claves de una columna JSON reordenadas (por largo y
     * después alfabéticamente); SQLite, como llegan. El orden no es parte del contrato.
     */
    private function assertSameIgnoringKeyOrder(array $expected, ?array $actual): void
    {
        $this->assertNotNull($actual);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    /**
     * Simula un documento anterior a FAC-01: sin copia del emisor.
     */
    private function withoutSnapshot(string $table, int $id): void
    {
        DB::table($table)->where('id', $id)->update(['issuer_snapshot' => null]);
    }

    public function test_issuing_copies_the_issuer_and_a_later_change_does_not_alter_it(): void
    {
        $this->workshop(self::WORKSHOP);
        $invoice = $this->issuedInvoice();

        $this->assertTrue($invoice['issuer_snapshot_available']);
        $this->assertSameIgnoringKeyOrder([
            'name' => 'Taller Centro',
            'legal_name' => 'Taller Centro S.A.',
            'tax_id' => '80000001-1',
            'activity' => 'Reparación de automotores',
            'address' => 'Av. España 123',
            'city' => 'Asunción',
            'phone' => '021 123 456',
            'email' => 'taller@example.com',
            'establishment_address' => null,
            'establishment_city' => null,
        ], $invoice['issuer']);
        $this->assertSame(InvoiceStamp::sole()->valid_from->toDateString(), $invoice['stamp']['valid_from']);

        // El taller se muda y cambia de razón social: la factura emitida conserva los datos de su emisión.
        $this->workshop(['company_legal_name' => 'Otra Razón S.R.L.', 'company_address' => 'Ruta 2 Km 15']);

        $shown = $this->getJson("/api/invoices/{$invoice['id']}")->assertOk()->json('data');
        $this->assertSame('Taller Centro S.A.', $shown['issuer']['legal_name']);
        $this->assertSame('Av. España 123', $shown['issuer']['address']);

        $pdf = $this->pdfData($invoice['id']);
        $this->assertSame('Taller Centro S.A.', $pdf['company']['legal_name']);
        $this->assertSame('Av. España 123', $pdf['company']['address']);
        $this->assertNull($pdf['issuerLegend']);

        $html = view('pdf.invoice', $pdf)->render();
        $this->assertStringContainsString('Taller Centro S.A.', $html);
        $this->assertStringNotContainsString('Otra Razón', $html);
    }

    public function test_a_document_without_copy_shows_the_current_data_with_the_legend(): void
    {
        $this->workshop(self::WORKSHOP);
        $invoice = $this->issuedInvoice();
        $this->withoutSnapshot('invoices', $invoice['id']);
        $this->workshop(['company_address' => 'Ruta 2 Km 15']);

        $shown = $this->getJson("/api/invoices/{$invoice['id']}")->assertOk()->json('data');
        $this->assertFalse($shown['issuer_snapshot_available']);
        $this->assertNull($shown['issuer']);

        $pdf = $this->pdfData($invoice['id']);
        $this->assertSame('Ruta 2 Km 15', $pdf['company']['address']);
        $this->assertSame(IssuerSnapshot::PDF_LEGEND, $pdf['issuerLegend']);
        $this->assertStringContainsString('Datos del emisor vigentes al reimprimir', view('pdf.invoice', $pdf)->render());

        // Anulada sigue sin copia y con la leyenda.
        $this->postJson("/api/invoices/{$invoice['id']}/cancel", ['reason' => 'Error de carga'])->assertOk();
        $this->assertSame(IssuerSnapshot::PDF_LEGEND, $this->pdfData($invoice['id'])['issuerLegend']);
    }

    public function test_a_draft_has_no_copy_yet_and_no_legend(): void
    {
        $draft = $this->readyInvoice();

        $shown = $this->getJson("/api/invoices/{$draft['id']}")->assertOk()->json('data');
        $this->assertNull($shown['issuer_snapshot_available']);
        $this->assertNull($shown['issuer']);
        $this->assertNull($shown['stamp']['valid_from']);
        $this->assertNull($this->pdfData($draft['id'])['issuerLegend']);
    }

    public function test_the_credit_note_copies_the_tax_id_and_legal_name(): void
    {
        $this->workshop(self::WORKSHOP);
        $creditNote = $this->creditNote($this->issuedInvoice());

        $this->assertTrue($creditNote['issuer_snapshot_available']);
        $this->assertSameIgnoringKeyOrder(['tax_id' => '80000001-1', 'legal_name' => 'Taller Centro S.A.'], $creditNote['issuer']);

        $this->withoutSnapshot('invoice_credit_notes', $creditNote['id']);
        $listed = $this->getJson("/api/invoices/{$creditNote['invoice_id']}/credit-notes")->assertOk()->json('data.0');
        $this->assertFalse($listed['issuer_snapshot_available']);
    }

    public function test_the_report_lists_the_documents_without_copy(): void
    {
        $this->workshop(self::WORKSHOP);
        $legacy = $this->issuedInvoice();
        $creditNote = $this->creditNote($legacy);
        $this->withoutSnapshot('invoices', $legacy['id']);
        $this->withoutSnapshot('invoice_credit_notes', $creditNote['id']);

        $withCopy = $this->issuedInvoice();
        $this->creditNote($withCopy);
        $this->readyInvoice();

        $report = $this->getJson('/api/reports/issuer-snapshots')->assertOk()->json('data');

        $this->assertSame(['invoices_count' => 1, 'credit_notes_count' => 1], $report['totals']);
        $this->assertSame($legacy['id'], $report['invoices'][0]['invoice_id']);
        $this->assertSame($legacy['number'], $report['invoices'][0]['number']);
        $this->assertSame('Emitida', $report['invoices'][0]['status']);
        $this->assertSame($creditNote['id'], $report['credit_notes'][0]['credit_note_id']);
        $this->assertSame($legacy['number'], $report['credit_notes'][0]['invoice_number']);

        $csv = $this->get('/api/reports/issuer-snapshots?format=csv')->assertOk();
        $this->assertSame('attachment; filename="reporte-documentos-sin-copia-del-emisor.csv"', $csv->headers->get('Content-Disposition'));
        $this->assertStringContainsString($legacy['number'], $csv->getContent());
        $this->get('/api/reports/issuer-snapshots?format=pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame(1, Invoice::whereNull('issuer_snapshot')->where('status', '!=', 'draft')->count());
        $this->assertSame(1, InvoiceCreditNote::whereNull('issuer_snapshot')->count());
    }

    public function test_only_the_administrator_sees_the_report(): void
    {
        foreach (['cajero', 'recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/reports/issuer-snapshots')->assertForbidden();
        }

        $this->actingAsAdmin();
        $this->getJson('/api/reports/issuer-snapshots')->assertOk();
    }

    /**
     * La migración crea el permiso y se lo da al administrador de un taller ya creado; `down()` lo quita.
     */
    public function test_the_migration_gives_the_permission_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000083_add_issuer_snapshot_report_permission.php');
        $admin = fn () => Role::findByName('administrador', 'api')->fresh()->permissions->pluck('name');

        $migration->down();
        $this->assertFalse(Permission::where('name', 'reports.issuer-snapshots')->exists());

        $migration->up();
        $migration->up();

        $this->assertTrue($admin()->contains('reports.issuer-snapshots'));
        $this->assertSame(1, Permission::where('name', 'reports.issuer-snapshots')->count());
    }
}
