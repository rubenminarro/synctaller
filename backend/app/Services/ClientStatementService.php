<?php

namespace App\Services;

use App\Exceptions\ClientException;
use App\Models\Client;
use App\Models\ClientCredit;
use App\Support\Format;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Estado de cuenta del cliente (COB-05, docs/diseno-cob-cobranza.md, reglas 1 a 6). No calcula saldos propios: los
 * movimientos y su saldo son los de `FinancialLedgerQuery` (FAC-07) y las facturas pendientes, con su vencimiento y
 * atraso, las de `ReportService::receivables` con el cliente, así que el saldo a hoy coincide con el reporte de cuentas
 * por cobrar (principio 1 del diseño). Exporta a CSV y PDF sin recalcular.
 */
class ClientStatementService
{
    /** Filas que admite el PDF de un estado de cuenta (R-5, docs/diseno-r5.md, sección 4). El CSV no tiene límite. */
    private const PDF_ROWS = 250;

    public function __construct(
        protected FinancialLedgerQuery $ledger,
        protected ReportService $reportService,
        protected DocumentPdfService $documentPdfService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Client $client, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $ledger = $this->ledger->forClient($client, $from, $to);
        $receivables = $this->reportService->receivables(null, $client->id);
        $row = $receivables['clients'][0] ?? null;

        return [
            'client' => [
                'id' => $client->id,
                'display_name' => $client->display_name,
                'document_number' => $client->document_number,
                'address' => $client->address,
                'phone' => $client->phone,
                'email' => $client->email,
            ],
            'from' => $ledger['from'],
            'to' => $ledger['to'],
            'as_of' => $receivables['as_of'],
            // Resumen a hoy (no al final del período): lo que debe y desde cuándo (regla 3, P-3).
            'summary' => [
                'balance' => $receivables['totals']['balance'],
                'overdue' => $receivables['totals']['overdue'],
                'pending_invoices_count' => $receivables['totals']['invoices_count'],
                'oldest_due_date' => $row['oldest_due_date'] ?? null,
                'max_days_overdue' => $row['max_days_overdue'] ?? 0,
                // COB-07: lo que el taller le debe al cliente, aparte de lo que el cliente debe (no se compensa solo).
                'credit_available' => $this->creditAvailable($client),
            ],
            'opening_balance' => $ledger['opening_balance'],
            'movements' => $ledger['movements'],
            'total_debit' => $ledger['total_debit'],
            'total_credit' => $ledger['total_credit'],
            'closing_balance' => $ledger['closing_balance'],
            'pending_invoices' => collect($receivables['invoices'] ?? [])->values()->all(),
        ];
    }

    /**
     * Lo disponible de los saldos a favor vigentes del cliente (COB-07, regla 5).
     */
    private function creditAvailable(Client $client): string
    {
        return ClientCredit::registered()
            ->where('client_id', $client->id)
            ->with(['applications', 'refunds'])
            ->get()
            ->reduce(fn (string $sum, ClientCredit $credit) => bcadd($sum, $credit->available(), 2), '0.00');
    }

    /**
     * CSV para Excel, como los reportes: UTF-8 con BOM, separador ";" y coma decimal.
     *
     * @return array{filename: string, content: string}
     */
    public function csv(array $statement): array
    {
        $handle = fopen('php://temp', 'r+');
        $put = fn (array $row) => fputcsv($handle, array_map(fn ($value) => $this->csvValue($value), $row), ';');

        $put(['Estado de cuenta']);
        $put(['Cliente', $statement['client']['display_name']]);
        $put(['Documento', $statement['client']['document_number']]);
        $put(['Período', $this->periodLabel($statement)]);
        $put(['Emitido', now()->format('Y-m-d H:i')]);
        $put([]);
        $put(['Resumen a hoy', $statement['as_of']]);
        $put(['Saldo', $statement['summary']['balance']]);
        $put(['Vencido', $statement['summary']['overdue']]);
        $put(['Facturas pendientes', $statement['summary']['pending_invoices_count']]);
        $put(['Máximo atraso (días)', $statement['summary']['max_days_overdue']]);
        $put(['Saldo a favor disponible', $statement['summary']['credit_available']]);
        $put([]);
        $put(['Movimientos']);
        $put(['Fecha', 'Documento', 'Factura', 'Descripción', 'Debe', 'Haber', 'Saldo']);
        $put(['', '', '', 'Saldo anterior', '', '', $statement['opening_balance']]);

        foreach ($statement['movements'] as $movement) {
            $put([
                $movement['date'], $movement['document_number'], $movement['invoice_number'], $movement['description'],
                $movement['debit'], $movement['credit'], $movement['balance'],
            ]);
        }

        $put(['', '', '', 'Totales', $statement['total_debit'], $statement['total_credit'], $statement['closing_balance']]);
        $put([]);
        $put(['Facturas pendientes']);
        $put(['Factura', 'Emisión', 'Condición', 'Vencimiento', 'Días de atraso', 'OT', 'Siniestro', 'Total', 'Saldo']);

        foreach ($statement['pending_invoices'] as $invoice) {
            $put([
                $invoice['number'], $invoice['issue_date'], $invoice['condition'], $invoice['due_date'],
                $invoice['days_overdue'], $invoice['work_order_code'], $invoice['claim_code'], $invoice['total'],
                $invoice['balance'],
            ]);
        }

        rewind($handle);
        $content = "\xEF\xBB\xBF".stream_get_contents($handle);
        fclose($handle);

        return ['filename' => $this->filename($statement, 'csv'), 'content' => $content];
    }

    /**
     * @return array{filename: string, content: string}
     */
    public function pdf(array $statement): array
    {
        $this->ensurePdfFits(count($statement['movements']) + count($statement['pending_invoices']));

        return $this->documentPdfService->render('pdf.statement', $this->filename($statement, 'pdf'), [
            'title' => 'Estado de cuenta',
            'statement' => $statement,
            'period' => $this->periodLabel($statement, 'd/m/Y'),
            'money' => fn ($amount) => Format::money($amount),
            'date' => fn (?string $date) => $date ? CarbonImmutable::parse($date)->format('d/m/Y') : '',
        ]);
    }

    /**
     * Un estado de cuenta se entrega completo: si no entra en el PDF se rechaza, no se recorta. Con mensaje propio, porque la
     * descarga muestra `message` y no los errores por campo.
     */
    public function ensurePdfFits(int $rows): void
    {
        if ($rows > self::PDF_ROWS) {
            $message = "El estado de cuenta tiene {$rows} filas y el PDF admite hasta ".self::PDF_ROWS.'. Elija un período más corto o descargue el CSV.';

            throw new ClientException($message, 422, 'VALIDATION_ERROR', ['format' => [$message]]);
        }
    }

    public function periodLabel(array $statement, string $format = 'Y-m-d'): string
    {
        $date = fn (?string $value) => $value ? CarbonImmutable::parse($value)->format($format) : null;
        $from = $date($statement['from']);
        $to = $date($statement['to']);

        return match (true) {
            $from && $to => "{$from} a {$to}",
            (bool) $from => "Desde {$from}",
            (bool) $to => "Hasta {$to}",
            default => 'Toda la historia',
        };
    }

    private function filename(array $statement, string $extension): string
    {
        $suffix = collect([$statement['from'], $statement['to']])->filter()->implode('_');

        return 'estado-de-cuenta-cliente-'.$statement['client']['id'].($suffix ? "_{$suffix}" : '').".{$extension}";
    }

    /**
     * Números con coma decimal (configuración regional de Excel en español), como en los reportes.
     */
    public function csvValue(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_numeric($value) && ! is_string($value) => str_replace('.', ',', (string) $value),
            is_string($value) && preg_match('/^-?\d+\.\d+$/', $value) === 1 => str_replace('.', ',', $value),
            default => (string) $value,
        };
    }
}
