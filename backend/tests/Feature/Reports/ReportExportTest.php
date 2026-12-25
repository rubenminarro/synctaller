<?php

namespace Tests\Feature\Reports;

use App\Services\DocumentPdfService;
use App\Services\ReportExportService;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Invoices\InvoiceTestCase;

class ReportExportTest extends InvoiceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    public function test_sales_report_exports_to_csv(): void
    {
        $this->actingAsAdmin();

        $invoice = $this->readyInvoice();
        $this->createStamp()->assertCreated();
        $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk();

        $from = now()->startOfMonth()->toDateString();
        $to = now()->endOfMonth()->toDateString();

        $response = $this->get('/api/reports/sales?format=csv')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition', "attachment; filename=\"reporte-ventas_{$from}_{$to}.csv\"");

        $csv = $response->getContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('"Reporte de ventas"', $csv);
        $this->assertStringContainsString("Período;\"{$from} a {$to}\"", $csv);
        $this->assertStringContainsString('Concepto;Valor', $csv);
        $this->assertStringContainsString('Facturas;1', $csv);
        $this->assertStringContainsString('"Gravadas 10%";225781,00', $csv);
        $this->assertStringContainsString('"Cobrado — Por medio de pago"', $csv);
    }

    public function test_every_report_exports_to_pdf_and_keeps_json_by_default(): void
    {
        $this->actingAsAdmin();

        foreach (['sales', 'budgets', 'profitability', 'productivity', 'inventory', 'clients'] as $report) {
            $response = $this->get("/api/reports/{$report}?format=pdf")
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf');

            $this->assertStringStartsWith('%PDF', $response->getContent());

            $this->get("/api/reports/{$report}?format=csv")->assertOk();
        }

        $this->getJson('/api/reports/sales')
            ->assertOk()
            ->assertJsonPath('message', 'Reporte de ventas obtenido correctamente.')
            ->assertJsonStructure(['data' => ['period', 'totals']]);

        $this->getJson('/api/reports/sales?format=xlsx')->assertStatus(422)->assertJsonValidationErrors(['format']);
    }

    /**
     * Las secciones que recibe la plantilla del PDF de un reporte, sin dibujarlo.
     */
    private function pdfSections(array $report): array
    {
        $sections = [];
        $this->mock(DocumentPdfService::class)->shouldReceive('render')->once()
            ->andReturnUsing(function (string $view, string $filename, array $data) use (&$sections) {
                $sections = $data['sections'];

                return ['filename' => $filename, 'content' => ''];
            });
        app(ReportExportService::class)->pdf('prueba', 'Prueba', $report);

        return $sections;
    }

    private function rows(int $rows, int $columns): array
    {
        return array_map(fn (int $row) => array_fill_keys(array_map(fn (int $i) => "column_{$i}", range(1, $columns)), $row), range(1, $rows));
    }

    /**
     * R-5, docs/diseno-r5.md, sección 4: hasta 250 filas por tabla, con una leyenda; el resumen y el CSV, completos.
     */
    public function test_the_pdf_prints_the_first_rows_of_a_long_table_and_the_csv_all_of_them(): void
    {
        $html = fn (array $sections) => view('pdf.report', [
            'company' => config('company'), 'logo' => null, 'generatedAt' => now(), 'watermark' => null, 'title' => 'Prueba', 'period' => '',
            'sections' => $sections,
        ])->render();

        $sections = $this->pdfSections(['totals' => ['clients_count' => 250], 'clients' => $this->rows(250, 3)]);
        $this->assertCount(250, $sections[1]['rows']);
        $this->assertStringNotContainsString('La lista completa está en el CSV', $html($sections));

        $report = ['totals' => ['clients_count' => 251], 'clients' => $this->rows(251, 3)];
        $sections = $this->pdfSections($report);
        $this->assertSame([['Clients count', '251']], $sections[0]['rows']);
        $this->assertCount(250, $sections[1]['rows']);
        $this->assertSame(['1', '1', '1'], $sections[1]['rows'][0]);
        $this->assertStringContainsString('Se muestran 250 de 251 filas. La lista completa está en el CSV.', $html($sections));
        $this->assertStringContainsString("\n251;251;251\n", app(ReportExportService::class)->csv('prueba', 'Prueba', $report)['content']);
    }

    /**
     * Varias tablas largas o anchas: 4000 celdas en total. Las chicas van enteras y las largas se reparten el resto.
     */
    public function test_the_pdf_shares_the_available_cells_between_the_long_tables(): void
    {
        $sections = $this->pdfSections([
            'totals' => ['total' => 1],
            'unsettled' => $this->rows(300, 12),
            'rejected' => $this->rows(3, 12),
            'awaiting_approval' => [],
            'unreconciled' => $this->rows(400, 12),
        ]);

        // (4000 − 2 del resumen − 36 de la chica) ÷ 2 tablas ÷ 12 columnas.
        $this->assertSame([1, 165, 3, 0, 165], array_map(fn (array $section) => count($section['rows']), $sections));
        $this->assertSame([1, 300, 3, 0, 400], array_column($sections, 'total_rows'));

        // Una sola tabla ancha, como la de siniestros.
        $this->assertCount(190, $this->pdfSections(['claims' => $this->rows(250, 21)])[0]['rows']);
    }

    public function test_export_keeps_report_permissions(): void
    {
        $this->actingAsRole('cajero');

        $this->get('/api/reports/sales?format=csv')->assertOk();
        $this->getJson('/api/reports/profitability?format=pdf')->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
    }
}
