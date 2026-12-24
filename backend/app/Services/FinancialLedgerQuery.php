<?php

namespace App\Services;

use App\Enums\ClientCreditStatus;
use App\Enums\CreditNoteStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\WithholdingStatus;
use App\Enums\WithholdingTax;
use App\Models\Client;
use App\Models\ClientCredit;
use App\Models\ClientCreditApplication;
use App\Models\Invoice;
use App\Models\InvoiceCreditNote;
use App\Models\InvoiceWithholding;
use App\Models\Payment;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * Movimientos financieros de un cliente (FAC-07, historial 2.167): facturas emitidas, pagos, notas de crédito,
 * retenciones y, desde COB-07, aplicaciones de saldos a favor y lo que una nota de crédito pasó a saldo a favor, con
 * saldo acumulado. Es una capa de consulta de solo lectura sobre los documentos que ya existen: no
 * guarda movimientos ni arma una contabilidad paralela, y su saldo a hoy es la suma de `Invoice::balance()` de las
 * facturas emitidas del cliente (plan FCS, principios 1 y 2). Una aseguradora se consulta por su cliente.
 *
 * Decisiones del usuario (P-1 a P-5): un documento anulado queda con su movimiento original y suma un contramovimiento
 * en la fecha de la anulación; cada movimiento va con la fecha del documento; con fecha de inicio, lo anterior se
 * resume en el saldo anterior. Montos con IVA, en guaraníes, como el saldo de la factura. Los borradores no cuentan.
 */
class FinancialLedgerQuery
{
    /** Orden dentro del mismo día: primero lo que se debe, después lo que lo cancela y al final las anulaciones. */
    private const ORDER = [
        'invoice' => 1,
        'credit_note' => 2,
        'withholding' => 3,
        'client_credit' => 4,
        'credit_application' => 5,
        'payment' => 6,
        'payment_cancellation' => 7,
        'credit_application_cancellation' => 8,
        'withholding_cancellation' => 9,
        'client_credit_cancellation' => 10,
        'credit_note_cancellation' => 11,
        'invoice_cancellation' => 12,
    ];

    /**
     * @return array{
     *     client_id: int,
     *     from: string|null,
     *     to: string|null,
     *     opening_balance: string,
     *     movements: list<array{date: string, type: string, document_id: int, document_number: string|null, invoice_id: int, invoice_number: string|null, description: string, debit: string, credit: string, balance: string}>,
     *     total_debit: string,
     *     total_credit: string,
     *     closing_balance: string
     * }
     */
    public function forClient(Client $client, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $from = $from ? CarbonImmutable::parse($from)->startOfDay() : null;
        $to = $to ? CarbonImmutable::parse($to)->startOfDay() : null;

        $movements = $this->movements($client)
            ->filter(fn (array $movement) => $to === null || $movement['date'] <= $to->toDateString())
            ->sort(fn (array $a, array $b) => [$a['date'], self::ORDER[$a['type']], $a['sequence']] <=> [$b['date'], self::ORDER[$b['type']], $b['sequence']])
            ->values();

        $before = $from === null ? collect() : $movements->filter(fn (array $movement) => $movement['date'] < $from->toDateString());
        $inPeriod = $from === null ? $movements : $movements->filter(fn (array $movement) => $movement['date'] >= $from->toDateString());

        $opening = $before->reduce(fn (string $sum, array $movement) => bcadd($sum, bcsub($movement['debit'], $movement['credit'], 2), 2), '0.00');
        $balance = $opening;
        $listed = [];

        foreach ($inPeriod as $movement) {
            $balance = bcadd($balance, bcsub($movement['debit'], $movement['credit'], 2), 2);
            unset($movement['sequence']);
            $listed[] = [...$movement, 'balance' => $balance];
        }

        return [
            'client_id' => $client->id,
            'from' => $from?->toDateString(),
            'to' => $to?->toDateString(),
            'opening_balance' => $opening,
            'movements' => $listed,
            'total_debit' => $this->sum(collect($listed)->pluck('debit')),
            'total_credit' => $this->sum(collect($listed)->pluck('credit')),
            'closing_balance' => $balance,
        ];
    }

    /**
     * Todos los movimientos del cliente, sin filtrar por período. Lee filas simples y solo las columnas que usa: una
     * aseguradora puede tener decenas de miles de movimientos, y armar un modelo por cada uno no entra en memoria (R-5).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function movements(Client $client): Collection
    {
        $invoices = $this->clientInvoices($client)
            ->get(['id', 'number', 'issue_date', 'total', 'status', 'cancelled_at'])
            ->keyBy('id');
        $movements = [];

        foreach ($invoices as $invoice) {
            $movements[] = $this->movement($invoice, 'invoice', $invoice->id, $invoice->issue_date, debit: $invoice->total, number: $invoice->number, description: "Factura {$invoice->number}");

            if ($invoice->status === InvoiceStatus::CANCELLED->value && $invoice->cancelled_at !== null) {
                $movements[] = $this->movement($invoice, 'invoice_cancellation', $invoice->id, $invoice->cancelled_at, credit: $invoice->total, number: $invoice->number, description: "Anulación de la factura {$invoice->number}");
            }
        }

        foreach ($this->documents(Payment::query(), $client, ['invoice_id', 'payment_date', 'amount', 'method', 'receipt_number']) as $payment) {
            array_push($movements, ...$this->paymentMovements($invoices[$payment->invoice_id], $payment));
        }

        foreach ($this->documents(InvoiceCreditNote::query(), $client, ['invoice_id', 'issue_date', 'total', 'number']) as $note) {
            array_push($movements, ...$this->creditNoteMovements($invoices[$note->invoice_id], $note));
        }

        foreach ($this->documents(InvoiceWithholding::query(), $client, ['invoice_id', 'withholding_date', 'amount', 'tax', 'certificate_number']) as $withholding) {
            array_push($movements, ...$this->withholdingMovements($invoices[$withholding->invoice_id], $withholding));
        }

        foreach ($this->documents(ClientCredit::query(), $client, ['source_invoice_id', 'credit_date', 'amount', 'code']) as $credit) {
            array_push($movements, ...$this->generatedCreditMovements($invoices[$credit->source_invoice_id], $credit));
        }

        $applications = $this->documents(ClientCreditApplication::query(), $client, ['invoice_id', 'client_credit_id', 'application_date', 'amount', 'code']);
        $creditCodes = ClientCredit::query()->toBase()
            ->whereIntegerInRaw('id', $applications->pluck('client_credit_id')->unique()->all())
            ->pluck('code', 'id');

        foreach ($applications as $application) {
            array_push($movements, ...$this->applicationMovements($invoices[$application->invoice_id], $application, $creditCodes[$application->client_credit_id] ?? null));
        }

        return collect($movements);
    }

    /**
     * Las facturas del cliente que tienen movimientos: emitidas y anuladas. Una anulada sin emitir no tiene fecha.
     */
    private function clientInvoices(Client $client): Builder
    {
        return Invoice::query()->toBase()
            ->where('client_id', $client->id)
            ->whereIn('status', [InvoiceStatus::ISSUED->value, InvoiceStatus::CANCELLED->value])
            ->whereNotNull('issue_date');
    }

    /**
     * Los documentos de esas facturas, también los anulados. La primera columna es la de la factura.
     *
     * @param  EloquentBuilder<Model>  $query
     * @param  list<string>  $columns
     * @return Collection<int, \stdClass>
     */
    private function documents(EloquentBuilder $query, Client $client, array $columns): Collection
    {
        return $query->toBase()
            ->whereIn($columns[0], $this->clientInvoices($client)->select('id'))
            ->get(['id', 'status', 'cancelled_at', ...$columns]);
    }

    private function paymentMovements(object $invoice, object $payment): array
    {
        $label = $payment->receipt_number ? "del pago {$payment->receipt_number}" : "del pago #{$payment->id}";
        $method = $payment->method ? ' en '.mb_strtolower(PaymentMethod::from($payment->method)->label()) : '';
        $movements = [$this->movement($invoice, 'payment', $payment->id, $payment->payment_date, credit: $payment->amount, number: $payment->receipt_number,
            description: 'Pago'.($payment->receipt_number ? " {$payment->receipt_number}" : '')."{$method} de la factura {$invoice->number}")];

        if ($payment->status === PaymentStatus::CANCELLED->value && $payment->cancelled_at !== null) {
            $movements[] = $this->movement($invoice, 'payment_cancellation', $payment->id, $payment->cancelled_at, debit: $payment->amount, number: $payment->receipt_number,
                description: "Anulación {$label} de la factura {$invoice->number}");
        }

        return $movements;
    }

    private function creditNoteMovements(object $invoice, object $note): array
    {
        $movements = [$this->movement($invoice, 'credit_note', $note->id, $note->issue_date, credit: $note->total, number: $note->number,
            description: "Nota de crédito {$note->number} de la factura {$invoice->number}")];

        if ($note->status === CreditNoteStatus::CANCELLED->value && $note->cancelled_at !== null) {
            $movements[] = $this->movement($invoice, 'credit_note_cancellation', $note->id, $note->cancelled_at, debit: $note->total, number: $note->number,
                description: "Anulación de la nota de crédito {$note->number} de la factura {$invoice->number}");
        }

        return $movements;
    }

    private function withholdingMovements(object $invoice, object $withholding): array
    {
        $tax = $withholding->tax ? WithholdingTax::from($withholding->tax)->label() : '';
        $movements = [$this->movement($invoice, 'withholding', $withholding->id, $withholding->withholding_date, credit: $withholding->amount, number: $withholding->certificate_number,
            description: "Retención de {$tax} {$withholding->certificate_number} de la factura {$invoice->number}")];

        if ($withholding->status === WithholdingStatus::CANCELLED->value && $withholding->cancelled_at !== null) {
            $movements[] = $this->movement($invoice, 'withholding_cancellation', $withholding->id, $withholding->cancelled_at, debit: $withholding->amount, number: $withholding->certificate_number,
                description: "Anulación de la retención {$withholding->certificate_number} de la factura {$invoice->number}");
        }

        return $movements;
    }

    /**
     * COB-09: lo que la nota de crédito superó del saldo pasa a saldo a favor y vuelve a la factura como cargo, para que
     * su saldo no quede negativo.
     */
    private function generatedCreditMovements(object $invoice, object $credit): array
    {
        $movements = [$this->movement($invoice, 'client_credit', $credit->id, $credit->credit_date, debit: $credit->amount, number: $credit->code,
            description: "Excedente de la factura {$invoice->number} al saldo a favor {$credit->code}")];

        if ($credit->status === ClientCreditStatus::CANCELLED->value && $credit->cancelled_at !== null) {
            $movements[] = $this->movement($invoice, 'client_credit_cancellation', $credit->id, $credit->cancelled_at, credit: $credit->amount, number: $credit->code,
                description: "Anulación del saldo a favor {$credit->code} de la factura {$invoice->number}");
        }

        return $movements;
    }

    /**
     * COB-07: la aplicación de un saldo a favor baja el saldo de la factura, como un pago, sin movimiento de dinero.
     */
    private function applicationMovements(object $invoice, object $application, ?string $creditCode): array
    {
        $movements = [$this->movement($invoice, 'credit_application', $application->id, $application->application_date, credit: $application->amount, number: $application->code,
            description: "Aplicación del saldo a favor {$creditCode} a la factura {$invoice->number}")];

        if ($application->status === PaymentStatus::CANCELLED->value && $application->cancelled_at !== null) {
            $movements[] = $this->movement($invoice, 'credit_application_cancellation', $application->id, $application->cancelled_at, debit: $application->amount, number: $application->code,
                description: "Anulación de la aplicación {$application->code} a la factura {$invoice->number}");
        }

        return $movements;
    }

    /**
     * Un movimiento. La fecha de una anulación es el día en que se anuló, en la zona del taller: la base guarda las fechas
     * en esa zona (APP_TIMEZONE), así que alcanza con los primeros diez caracteres.
     */
    private function movement(
        object $invoice,
        string $type,
        int $documentId,
        string $date,
        string $description,
        mixed $debit = '0',
        mixed $credit = '0',
        ?string $number = null,
    ): array {
        return [
            'date' => substr($date, 0, 10),
            'type' => $type,
            'document_id' => $documentId,
            'document_number' => $number,
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->number,
            'description' => $description,
            'debit' => Decimal::of($debit, 2),
            'credit' => Decimal::of($credit, 2),
            // Desempate estable dentro del mismo día y tipo: el orden de alta.
            'sequence' => $documentId,
        ];
    }

    private function sum(Collection $amounts): string
    {
        return $amounts->reduce(fn (string $sum, string $amount) => bcadd($sum, $amount, 2), '0.00');
    }
}
