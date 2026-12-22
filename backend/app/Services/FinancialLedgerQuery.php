<?php

namespace App\Services;

use App\Enums\ClientCreditStatus;
use App\Enums\CreditNoteStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\WithholdingStatus;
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
            ->sortBy([
                ['date', 'asc'],
                fn (array $a, array $b) => self::ORDER[$a['type']] <=> self::ORDER[$b['type']],
                ['sequence', 'asc'],
            ])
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
     * Todos los movimientos del cliente, sin filtrar por período.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function movements(Client $client): Collection
    {
        $invoices = Invoice::query()
            ->where('client_id', $client->id)
            ->whereIn('status', [InvoiceStatus::ISSUED, InvoiceStatus::CANCELLED])
            ->whereNotNull('issue_date')
            ->with([
                'payments' => fn ($q) => $q->orderBy('id'),
                'creditNotes' => fn ($q) => $q->orderBy('id'),
                'withholdings' => fn ($q) => $q->orderBy('id'),
                'creditApplications.credit',
                'generatedCredits',
            ])
            ->orderBy('id')
            ->get();

        $movements = collect();

        foreach ($invoices as $invoice) {
            $movements->push($this->movement($invoice, 'invoice', $invoice, $invoice->issue_date, debit: $invoice->total, description: "Factura {$invoice->number}"));

            if ($invoice->status === InvoiceStatus::CANCELLED && $invoice->cancelled_at !== null) {
                $movements->push($this->movement($invoice, 'invoice_cancellation', $invoice, $invoice->cancelled_at, credit: $invoice->total, description: "Anulación de la factura {$invoice->number}"));
            }

            foreach ($invoice->payments as $payment) {
                $movements->push(...$this->paymentMovements($invoice, $payment));
            }

            foreach ($invoice->creditNotes as $note) {
                $movements->push(...$this->creditNoteMovements($invoice, $note));
            }

            foreach ($invoice->withholdings as $withholding) {
                $movements->push(...$this->withholdingMovements($invoice, $withholding));
            }

            foreach ($invoice->generatedCredits as $credit) {
                $movements->push(...$this->generatedCreditMovements($invoice, $credit));
            }

            foreach ($invoice->creditApplications as $application) {
                $movements->push(...$this->applicationMovements($invoice, $application));
            }
        }

        return $movements;
    }

    private function paymentMovements(Invoice $invoice, Payment $payment): array
    {
        $label = $payment->receipt_number ? "del pago {$payment->receipt_number}" : "del pago #{$payment->id}";
        $method = $payment->method ? ' en '.mb_strtolower($payment->method->label()) : '';
        $movements = [$this->movement($invoice, 'payment', $payment, $payment->payment_date, credit: $payment->amount, number: $payment->receipt_number,
            description: 'Pago'.($payment->receipt_number ? " {$payment->receipt_number}" : '')."{$method} de la factura {$invoice->number}")];

        if ($payment->status === PaymentStatus::CANCELLED && $payment->cancelled_at !== null) {
            $movements[] = $this->movement($invoice, 'payment_cancellation', $payment, $payment->cancelled_at, debit: $payment->amount, number: $payment->receipt_number,
                description: "Anulación {$label} de la factura {$invoice->number}");
        }

        return $movements;
    }

    private function creditNoteMovements(Invoice $invoice, InvoiceCreditNote $note): array
    {
        $movements = [$this->movement($invoice, 'credit_note', $note, $note->issue_date, credit: $note->total, number: $note->number,
            description: "Nota de crédito {$note->number} de la factura {$invoice->number}")];

        if ($note->status === CreditNoteStatus::CANCELLED && $note->cancelled_at !== null) {
            $movements[] = $this->movement($invoice, 'credit_note_cancellation', $note, $note->cancelled_at, debit: $note->total, number: $note->number,
                description: "Anulación de la nota de crédito {$note->number} de la factura {$invoice->number}");
        }

        return $movements;
    }

    private function withholdingMovements(Invoice $invoice, InvoiceWithholding $withholding): array
    {
        $tax = $withholding->tax?->label() ?? '';
        $movements = [$this->movement($invoice, 'withholding', $withholding, $withholding->withholding_date, credit: $withholding->amount, number: $withholding->certificate_number,
            description: "Retención de {$tax} {$withholding->certificate_number} de la factura {$invoice->number}")];

        if ($withholding->status === WithholdingStatus::CANCELLED && $withholding->cancelled_at !== null) {
            $movements[] = $this->movement($invoice, 'withholding_cancellation', $withholding, $withholding->cancelled_at, debit: $withholding->amount, number: $withholding->certificate_number,
                description: "Anulación de la retención {$withholding->certificate_number} de la factura {$invoice->number}");
        }

        return $movements;
    }

    /**
     * COB-09: lo que la nota de crédito superó del saldo pasa a saldo a favor y vuelve a la factura como cargo, para que
     * su saldo no quede negativo.
     */
    private function generatedCreditMovements(Invoice $invoice, ClientCredit $credit): array
    {
        $movements = [$this->movement($invoice, 'client_credit', $credit, $credit->credit_date, debit: $credit->amount, number: $credit->code,
            description: "Excedente de la factura {$invoice->number} al saldo a favor {$credit->code}")];

        if ($credit->status === ClientCreditStatus::CANCELLED && $credit->cancelled_at !== null) {
            $movements[] = $this->movement($invoice, 'client_credit_cancellation', $credit, $credit->cancelled_at, credit: $credit->amount, number: $credit->code,
                description: "Anulación del saldo a favor {$credit->code} de la factura {$invoice->number}");
        }

        return $movements;
    }

    /**
     * COB-07: la aplicación de un saldo a favor baja el saldo de la factura, como un pago, sin movimiento de dinero.
     */
    private function applicationMovements(Invoice $invoice, ClientCreditApplication $application): array
    {
        $credit = $application->credit?->code;
        $movements = [$this->movement($invoice, 'credit_application', $application, $application->application_date, credit: $application->amount, number: $application->code,
            description: "Aplicación del saldo a favor {$credit} a la factura {$invoice->number}")];

        if ($application->status === PaymentStatus::CANCELLED && $application->cancelled_at !== null) {
            $movements[] = $this->movement($invoice, 'credit_application_cancellation', $application, $application->cancelled_at, debit: $application->amount, number: $application->code,
                description: "Anulación de la aplicación {$application->code} a la factura {$invoice->number}");
        }

        return $movements;
    }

    /**
     * Un movimiento. La fecha de una anulación es el día en que se anuló, en la zona del taller.
     */
    private function movement(
        Invoice $invoice,
        string $type,
        Invoice|Payment|InvoiceCreditNote|InvoiceWithholding|ClientCredit|ClientCreditApplication $document,
        CarbonInterface $date,
        string $description,
        mixed $debit = '0',
        mixed $credit = '0',
        ?string $number = null,
    ): array {
        return [
            'date' => CarbonImmutable::parse($date)->setTimezone(config('app.timezone'))->toDateString(),
            'type' => $type,
            'document_id' => $document->id,
            'document_number' => $document instanceof Invoice ? $invoice->number : $number,
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->number,
            'description' => $description,
            'debit' => Decimal::of($debit, 2),
            'credit' => Decimal::of($credit, 2),
            // Desempate estable dentro del mismo día y tipo: el orden de alta.
            'sequence' => $document->id,
        ];
    }

    private function sum(Collection $amounts): string
    {
        return $amounts->reduce(fn (string $sum, string $amount) => bcadd($sum, $amount, 2), '0.00');
    }
}
