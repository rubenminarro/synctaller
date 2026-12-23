<?php

namespace App\Services;

use App\Enums\ClientRefundStatus;
use App\Enums\CreditNoteStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\WithholdingStatus;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceCreditNote;
use App\Models\SystemSetting;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Revisiones de integridad de un taller (VAL-05, docs/diseno-val.md; reglas 6.57), sobre el taller activo. Solo lee: no
 * corrige nada. Devuelve los hallazgos, que son errores de datos, y las notas, que cuentan lo que se encontró y es
 * esperable o está permitido. Ninguna lleva nombres de personas: solo ids, números de documento, fechas e importes,
 * para que la salida se pueda compartir.
 *
 *  1. Saldo: el de cada factura (`Invoice::balance()`, la única fórmula) está entre 0 y el total; una factura anulada no
 *     tiene cobros, notas, retenciones ni aplicaciones vigentes (lo que exige `InvoiceService::cancel`); y, por cliente,
 *     la suma de los saldos coincide con el saldo final de su libro de movimientos (`FinancialLedgerQuery`), que se arma
 *     documento por documento.
 *  2. Reparto: las invariantes de `AllocationIntegrityService` (SIN-05).
 *  3. Efectivo sin sesión de caja: cobros, pagos a proveedores y devoluciones vigentes en efectivo sin sesión. Antes de
 *     la primera sesión del taller son esperables; después, con `cash.session_required` apagado, están permitidos (D-07a)
 *     y se informan; después de encenderlo, son un hallazgo.
 *  4. Copia del emisor (FAC-01): un documento sin copia con fecha anterior o igual a la del primero que la tiene es
 *     esperable (D-06b); uno posterior, un hallazgo.
 */
class IntegrityCheckService
{
    public const BALANCE = 'Saldo';

    public const ALLOCATION = 'Reparto';

    public const CASH = 'Efectivo sin sesión';

    public const ISSUER = 'Copia del emisor';

    public function __construct(
        protected AllocationIntegrityService $allocations,
        protected FinancialLedgerQuery $ledger
    ) {}

    /**
     * @return array{
     *     findings: list<array{check: string, document: string, detail: string}>,
     *     notes: list<array{check: string, kind: string, detail: string}>
     * }
     */
    public function run(): array
    {
        $findings = [];
        $notes = [];

        foreach ([$this->balances(), $this->allocationFindings(), $this->cashWithoutSession(), $this->issuerSnapshots()] as $result) {
            array_push($findings, ...$result['findings']);
            array_push($notes, ...$result['notes']);
        }

        return ['findings' => $findings, 'notes' => $notes];
    }

    private function balances(): array
    {
        $findings = [];

        $invoices = Invoice::whereIn('status', [InvoiceStatus::ISSUED, InvoiceStatus::CANCELLED])
            ->with(['payments', 'creditNotes', 'withholdings', 'creditApplications', 'generatedCredits'])
            ->orderBy('id')
            ->get();

        foreach ($invoices as $invoice) {
            $document = $this->invoiceLabel($invoice);

            if ($invoice->status === InvoiceStatus::CANCELLED) {
                $live = collect([
                    'cobros' => $invoice->payments->where('status', PaymentStatus::REGISTERED)->count(),
                    'notas de crédito' => $invoice->creditNotes->where('status', CreditNoteStatus::REGISTERED)->count(),
                    'retenciones' => $invoice->withholdings->where('status', WithholdingStatus::REGISTERED)->count(),
                    'aplicaciones de saldo a favor' => $invoice->creditApplications->where('status', PaymentStatus::REGISTERED)->count(),
                ])->filter();

                if ($live->isNotEmpty()) {
                    $findings[] = $this->finding(self::BALANCE, $document, 'Anulada con documentos vigentes: '
                        .$live->map(fn (int $count, string $kind) => "{$count} {$kind}")->implode(', ').'.');
                }

                continue;
            }

            $balance = $invoice->balance();

            if (bccomp($balance, '0', 2) < 0) {
                $findings[] = $this->finding(self::BALANCE, $document, "Saldo negativo: {$balance} (total {$invoice->total}).");
            } elseif (bccomp($balance, (string) $invoice->total, 2) > 0) {
                $findings[] = $this->finding(self::BALANCE, $document, "Saldo {$balance} mayor que el total {$invoice->total}.");
            }
        }

        $byClient = $invoices->where('status', InvoiceStatus::ISSUED)->groupBy('client_id')
            ->map(fn (Collection $group) => $group->reduce(fn (string $sum, Invoice $invoice) => bcadd($sum, $invoice->balance(), 2), '0.00'));
        $clientIds = $invoices->pluck('client_id')->unique()->sort()->values();

        foreach (Client::withTrashed()->whereIn('id', $clientIds)->orderBy('id')->get() as $client) {
            $expected = $byClient[$client->id] ?? '0.00';
            $closing = $this->ledger->forClient($client)['closing_balance'];

            if (bccomp($expected, $closing, 2) !== 0) {
                $findings[] = $this->finding(self::BALANCE, "Cliente #{$client->id}",
                    "La suma de los saldos de sus facturas ({$expected}) no coincide con el saldo final de su estado de cuenta ({$closing}).");
            }
        }

        return [
            'findings' => $findings,
            'notes' => [$this->note(self::BALANCE, 'revisado', "{$invoices->count()} factura(s) emitidas o anuladas de {$clientIds->count()} cliente(s).")],
        ];
    }

    private function allocationFindings(): array
    {
        $findings = array_map(fn (array $finding) => $this->finding(
            self::ALLOCATION,
            collect(['Siniestro '.($finding['claim'] ?? '—'), $finding['work_order'] ? "OT {$finding['work_order']}" : null, $finding['version'] ? "versión {$finding['version']}" : null])->filter()->implode(', '),
            "{$finding['invariant']}: {$finding['detail']}"
        ), $this->allocations->findings());

        return ['findings' => $findings, 'notes' => [$this->note(self::ALLOCATION, 'revisado', 'Invariantes del reparto de SIN-05.')]];
    }

    private function cashWithoutSession(): array
    {
        $rows = collect()
            ->concat(DB::table('payments')->where('method', PaymentMethod::CASH->value)->where('status', PaymentStatus::REGISTERED->value)
                ->whereNull('cash_session_id')->get(['id', 'receipt_number as number', 'amount', 'created_at'])
                ->map(fn ($row) => ['document' => 'Cobro #'.$row->id.($row->number ? " ({$row->number})" : ''), ...(array) $row]))
            ->concat(DB::table('supplier_payments')->where('method', PaymentMethod::CASH->value)->where('status', PaymentStatus::REGISTERED->value)
                ->whereNull('cash_session_id')->get(['id', 'code as number', 'amount', 'created_at'])
                ->map(fn ($row) => ['document' => "Pago a proveedor {$row->number}", ...(array) $row]))
            ->concat(DB::table('client_refunds')->where('method', PaymentMethod::CASH->value)->where('status', ClientRefundStatus::REGISTERED->value)
                ->whereNull('cash_session_id')->get(['id', 'code as number', 'amount', 'created_at'])
                ->map(fn ($row) => ['document' => "Devolución {$row->number}", ...(array) $row]));

        $firstSession = DB::table('cash_sessions')->min('opened_at');
        // El ajuste guardado en la base del taller, no `config()`: desde la consola, activar el taller no aplica sus ajustes
        // (lo hace `TenantRuntime::ensureReady()` en los requests y los jobs). Sin ajuste guardado vale el del `.env`.
        // Encendido desde la última vez que cambió: una vez encendido, apagado y vuelto a encender, cuenta el último.
        $setting = SystemSetting::where('key', 'cash.session_required')->first();
        $sessionRequired = $setting ? $setting->value === '1' : (bool) config('cash.session_required');
        $requiredSince = $sessionRequired ? ($setting?->updated_at?->toDateTimeString() ?? $firstSession) : null;

        $before = $rows->filter(fn (array $row) => $firstSession === null || $row['created_at'] < $firstSession);
        $required = $rows->filter(fn (array $row) => $requiredSince !== null && $row['created_at'] >= $requiredSince);
        $allowed = $rows->diffKeys($before)->diffKeys($required);

        $findings = $required->map(fn (array $row) => $this->finding(self::CASH, $row['document'],
            "Registrado el {$row['created_at']}, con la sesión de caja obligatoria desde el {$requiredSince}; importe {$row['amount']}."))->values()->all();

        $notes = [];

        if ($before->isNotEmpty()) {
            $notes[] = $this->note(self::CASH, 'esperable', $this->cashSummary($before).', anteriores a la primera sesión de caja'
                .($firstSession ? " ({$firstSession})" : ': el taller nunca abrió una').'.');
        }

        if ($allowed->isNotEmpty()) {
            $notes[] = $this->note(self::CASH, 'permitido', $this->cashSummary($allowed).', con la sesión de caja no obligatoria (D-07a).');
        }

        return ['findings' => $findings, 'notes' => $notes];
    }

    private function issuerSnapshots(): array
    {
        $withSnapshot = collect([
            Invoice::where('status', '!=', InvoiceStatus::DRAFT)->whereNotNull('issuer_snapshot')->min('issue_date'),
            InvoiceCreditNote::whereNotNull('issuer_snapshot')->min('issue_date'),
        ])->filter()->map(fn ($date) => substr((string) $date, 0, 10))->min();

        $missing = Invoice::where('status', '!=', InvoiceStatus::DRAFT)->whereNull('issuer_snapshot')->orderBy('id')->get(['id', 'number', 'issue_date'])
            ->map(fn (Invoice $invoice) => ['document' => $this->invoiceLabel($invoice), 'date' => $this->date($invoice->issue_date)])
            ->concat(InvoiceCreditNote::whereNull('issuer_snapshot')->orderBy('id')->get(['id', 'number', 'issue_date'])
                ->map(fn (InvoiceCreditNote $note) => ['document' => "Nota de crédito #{$note->id} ({$note->number})", 'date' => $this->date($note->issue_date)]));

        $late = $missing->filter(fn (array $row) => $withSnapshot !== null && $row['date'] !== null && $row['date'] > $withSnapshot);
        $expected = $missing->diffKeys($late);

        $findings = $late->map(fn (array $row) => $this->finding(self::ISSUER, $row['document'],
            "Sin copia del emisor, con fecha {$row['date']}, posterior al primer documento que la tiene ({$withSnapshot})."))->values()->all();

        $notes = $expected->isEmpty() ? [] : [$this->note(self::ISSUER, 'esperable',
            "{$expected->count()} documento(s) sin copia, anteriores a FAC-01".($withSnapshot ? " (primer documento con copia: {$withSnapshot})" : '').' (D-06b).')];

        return ['findings' => $findings, 'notes' => $notes];
    }

    private function cashSummary(Collection $rows): string
    {
        $total = $rows->reduce(fn (string $sum, array $row) => bcadd($sum, (string) $row['amount'], 2), '0.00');

        return "{$rows->count()} registro(s) en efectivo sin sesión por {$total}, del {$rows->min('created_at')} al {$rows->max('created_at')}";
    }

    private function invoiceLabel(Invoice $invoice): string
    {
        return "Factura #{$invoice->id}".($invoice->number ? " ({$invoice->number})" : '');
    }

    private function date(mixed $date): ?string
    {
        return $date instanceof CarbonInterface ? $date->toDateString() : ($date ? substr((string) $date, 0, 10) : null);
    }

    /**
     * @return array{check: string, document: string, detail: string}
     */
    private function finding(string $check, string $document, string $detail): array
    {
        return ['check' => $check, 'document' => $document, 'detail' => $detail];
    }

    /**
     * @return array{check: string, kind: string, detail: string}
     */
    private function note(string $check, string $kind, string $detail): array
    {
        return ['check' => $check, 'kind' => $kind, 'detail' => $detail];
    }
}
