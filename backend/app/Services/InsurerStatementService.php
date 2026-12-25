<?php

namespace App\Services;

use App\Models\Claim;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Support\Format;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Estado de cuenta por aseguradora (ASE-01, docs/diseno-ase.md, reglas 1 a 7). Es el estado de cuenta del cliente de la
 * aseguradora (`ClientStatementService`, COB-05), sin saldos propios, con el siniestro de cada factura, la antigüedad de
 * lo pendiente y el saldo agrupado por siniestro. Exporta a CSV y PDF sin recalcular.
 */
class InsurerStatementService
{
    /** Tramos de antigüedad, como `ReportService::receivableTotals` (días de atraso, desde y hasta). */
    private const AGING = [
        'not_overdue' => [0, 0],
        'days_1_30' => [1, 30],
        'days_31_60' => [31, 60],
        'days_61_90' => [61, 90],
        'days_over_90' => [91, null],
    ];

    public function __construct(
        protected ClientStatementService $clientStatement,
        protected DocumentPdfService $documentPdfService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Insurer $insurer, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $insurer->loadMissing(['client', 'contacts']);
        $statement = $this->clientStatement->build($insurer->client, $from, $to);
        $claims = $this->claimsByInvoice($insurer, collect([...$statement['movements'], ...$statement['pending_invoices']])->pluck('invoice_id')->unique());
        $withClaim = fn (array $row) => [...$row, 'claim' => $claims[$row['invoice_id']] ?? null];

        $pending = collect($statement['pending_invoices'])->map($withClaim)->values();

        return [
            'insurer' => [
                'id' => $insurer->id,
                'code' => $insurer->code,
                'status' => ['value' => $insurer->status->value, 'label' => $insurer->status->label()],
                'payment_term_days' => $insurer->payment_term_days,
                'billing_recipient' => $insurer->billingRecipient(),
            ],
            ...$statement,
            'summary' => [
                ...$statement['summary'],
                'payment_term_days' => $insurer->payment_term_days,
                'aging' => $this->aging($pending),
            ],
            'movements' => collect($statement['movements'])->map($withClaim)->values()->all(),
            'pending_invoices' => $pending->all(),
            'by_claim' => $this->byClaim($pending),
        ];
    }

    /**
     * Siniestro de las facturas indicadas del cliente de la aseguradora que salen de un reparto (regla 2), por id de
     * factura.
     *
     * @param  Collection<int, int>  $invoiceIds
     * @return array<int, array<string, mixed>>
     */
    private function claimsByInvoice(Insurer $insurer, Collection $invoiceIds): array
    {
        return Invoice::select(['id', 'allocation_id'])
            ->where('client_id', $insurer->client_id)
            ->whereIntegerInRaw('id', $invoiceIds->all())
            ->whereNotNull('allocation_id')
            ->with(['allocation.claim.reception.vehicle', 'allocation.claim.reception.client'])
            ->get()
            ->filter(fn (Invoice $invoice) => $invoice->allocation?->claim !== null)
            ->mapWithKeys(fn (Invoice $invoice) => [$invoice->id => $this->claimData($invoice->allocation->claim)])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function claimData(Claim $claim): array
    {
        return [
            'id' => $claim->id,
            'code' => $claim->code,
            'claim_number' => $claim->claim_number,
            'policy_number' => $claim->policy_number,
            'plate' => $claim->reception?->vehicle?->plate,
            'insured_name' => $claim->reception?->client?->display_name,
        ];
    }

    /**
     * Saldo pendiente por tramo de atraso (regla 4), sobre las mismas facturas pendientes del resumen.
     *
     * @return array<string, string>
     */
    private function aging(Collection $pending): array
    {
        return collect(self::AGING)->map(fn (array $range) => $this->sum($pending
            ->filter(fn (array $row) => $row['days_overdue'] >= $range[0] && ($range[1] === null || $row['days_overdue'] <= $range[1]))
            ->pluck('balance')))->all();
    }

    /**
     * Saldo a hoy agrupado por siniestro (regla 3, P-3); las facturas sin siniestro, en una fila aparte al final.
     *
     * @return list<array<string, mixed>>
     */
    private function byClaim(Collection $pending): array
    {
        return $pending
            ->groupBy(fn (array $row) => $row['claim']['id'] ?? 0)
            ->map(fn (Collection $rows) => [
                'claim' => $rows->first()['claim'],
                'invoices_count' => $rows->count(),
                'balance' => $this->sum($rows->pluck('balance')),
                'overdue' => $this->sum($rows->where('days_overdue', '>', 0)->pluck('balance')),
                'max_days_overdue' => $rows->max('days_overdue'),
            ])
            ->sortBy(fn (array $row) => $row['claim'] === null ? PHP_INT_MAX : $row['claim']['id'])
            ->values()
            ->all();
    }

    /**
     * CSV para Excel, como el del cliente, con las columnas del siniestro.
     *
     * @return array{filename: string, content: string}
     */
    public function csv(array $statement): array
    {
        $handle = fopen('php://temp', 'r+');
        $put = fn (array $row) => fputcsv($handle, array_map(fn ($value) => $this->clientStatement->csvValue($value), $row), ';');
        $claim = fn (?array $claim, string $key) => $claim[$key] ?? null;

        $put(['Estado de cuenta de la aseguradora']);
        $put(['Aseguradora', $statement['client']['display_name']]);
        $put(['Código', $statement['insurer']['code']]);
        $put(['RUC', $statement['client']['document_number']]);
        $put(['Plazo de pago (días)', $statement['insurer']['payment_term_days']]);
        $put(['Período', $this->clientStatement->periodLabel($statement)]);
        $put(['Emitido', now()->format('Y-m-d H:i')]);
        $put([]);
        $put(['Resumen a hoy', $statement['as_of']]);
        $put(['Saldo', $statement['summary']['balance']]);
        $put(['Vencido', $statement['summary']['overdue']]);
        $put(['Facturas pendientes', $statement['summary']['pending_invoices_count']]);
        $put(['Máximo atraso (días)', $statement['summary']['max_days_overdue']]);
        $put(['Al día', $statement['summary']['aging']['not_overdue']]);
        $put(['De 1 a 30 días', $statement['summary']['aging']['days_1_30']]);
        $put(['De 31 a 60 días', $statement['summary']['aging']['days_31_60']]);
        $put(['De 61 a 90 días', $statement['summary']['aging']['days_61_90']]);
        $put(['Más de 90 días', $statement['summary']['aging']['days_over_90']]);
        $put(['Saldo a favor disponible', $statement['summary']['credit_available']]);
        $put([]);
        $put(['Movimientos']);
        $put(['Fecha', 'Documento', 'Factura', 'Siniestro', 'N.º de siniestro', 'Chapa', 'Descripción', 'Debe', 'Haber', 'Saldo']);
        $put(['', '', '', '', '', '', 'Saldo anterior', '', '', $statement['opening_balance']]);

        foreach ($statement['movements'] as $movement) {
            $put([
                $movement['date'], $movement['document_number'], $movement['invoice_number'], $claim($movement['claim'], 'code'),
                $claim($movement['claim'], 'claim_number'), $claim($movement['claim'], 'plate'), $movement['description'],
                $movement['debit'], $movement['credit'], $movement['balance'],
            ]);
        }

        $put(['', '', '', '', '', '', 'Totales', $statement['total_debit'], $statement['total_credit'], $statement['closing_balance']]);
        $put([]);
        $put(['Facturas pendientes']);
        $put(['Factura', 'Emisión', 'Condición', 'Vencimiento', 'Días de atraso', 'OT', 'Siniestro', 'N.º de siniestro',
            'Póliza', 'Chapa', 'Asegurado', 'Total', 'Saldo']);

        foreach ($statement['pending_invoices'] as $invoice) {
            $put([
                $invoice['number'], $invoice['issue_date'], $invoice['condition'], $invoice['due_date'], $invoice['days_overdue'],
                $invoice['work_order_code'], $claim($invoice['claim'], 'code'), $claim($invoice['claim'], 'claim_number'),
                $claim($invoice['claim'], 'policy_number'), $claim($invoice['claim'], 'plate'),
                $claim($invoice['claim'], 'insured_name'), $invoice['total'], $invoice['balance'],
            ]);
        }

        $put([]);
        $put(['Saldo por siniestro']);
        $put(['Siniestro', 'N.º de siniestro', 'Chapa', 'Facturas', 'Saldo', 'Vencido', 'Máximo atraso (días)']);

        foreach ($statement['by_claim'] as $row) {
            $put([
                $row['claim'] ? $row['claim']['code'] : 'Sin siniestro', $claim($row['claim'], 'claim_number'),
                $claim($row['claim'], 'plate'), $row['invoices_count'], $row['balance'], $row['overdue'], $row['max_days_overdue'],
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
        $this->clientStatement->ensurePdfFits(count($statement['movements']) + count($statement['pending_invoices']) + count($statement['by_claim']));

        return $this->documentPdfService->render('pdf.insurer-statement', $this->filename($statement, 'pdf'), [
            'title' => 'Estado de cuenta de la aseguradora',
            'statement' => $statement,
            'period' => $this->clientStatement->periodLabel($statement, 'd/m/Y'),
            'money' => fn ($amount) => Format::money($amount),
            'date' => fn (?string $date) => $date ? CarbonImmutable::parse($date)->format('d/m/Y') : '',
        ]);
    }

    private function filename(array $statement, string $extension): string
    {
        $suffix = collect([$statement['from'], $statement['to']])->filter()->implode('_');

        return 'estado-de-cuenta-aseguradora-'.$statement['insurer']['id'].($suffix ? "_{$suffix}" : '').".{$extension}";
    }

    private function sum(Collection $amounts): string
    {
        return $amounts->reduce(fn (string $sum, $amount) => bcadd($sum, (string) $amount, 2), '0.00');
    }
}
