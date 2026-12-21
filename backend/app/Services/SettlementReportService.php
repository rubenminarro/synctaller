<?php

namespace App\Services;

use App\Enums\BankReconciliationStatus;
use App\Enums\CardSettlementStatus;
use App\Enums\OperationApprovalStatus;
use App\Enums\PaymentBatchStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentSettlementStatus;
use App\Enums\PaymentStatus;
use App\Enums\ReconciliationMovementType;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationUnregisteredLine;
use App\Models\CardSettlement;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Models\PaymentBatch;
use App\Models\PaymentBatchSettlement;
use App\Models\PaymentSettlement;
use App\Support\Decimal;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reportes de la acreditación de los cobros (CON-05, docs/diseno-con-05.md, reglas 6.52): pendientes a hoy, comisiones
 * y gastos del período y diferencias del período. Solo lectura: leen lo que registraron CON-02 a CON-04 y no cambian
 * nada. Lo anulado no cuenta. Importes en guaraníes con BCMath.
 */
class SettlementReportService
{
    /**
     * Tramos de antigüedad de lo sin acreditar, en días desde el cobro o el lote (P-3): [clave, rótulo, desde, hasta].
     */
    private const AGE_BUCKETS = [
        ['days_0_7', 'Hasta 7 días', 0, 7],
        ['days_8_15', 'De 8 a 15 días', 8, 15],
        ['days_16_30', 'De 16 a 30 días', 16, 30],
        ['days_over_30', 'Más de 30 días', 31, null],
    ];

    /**
     * Importes de una liquidación que se informan y se suman por procesadora.
     */
    private const CARD_AMOUNTS = [
        'gross_amount',
        'commission_amount',
        'commission_vat_amount',
        'vat_withholding_amount',
        'income_withholding_amount',
        'expected_net_amount',
        'credited_amount',
        'difference_amount',
    ];

    public function __construct(
        protected BankReconciliationService $reconciliationService
    ) {}

    /**
     * Reporte 1 (reglas 5 y 6): lo pendiente hoy, en cinco bloques. `method` filtra lo sin acreditar, lo que está en
     * aprobación y lo rechazado; `bank_account_id`, todo lo que tiene cuenta (en aprobación, rechazado, sin conciliar y
     * partidas sin registro).
     */
    public function pending(?int $bankAccountId = null, ?PaymentMethod $method = null): array
    {
        $today = today();

        $unsettled = $this->unsettledPayments($method, $today)
            ->concat($this->unsettledBatches($method, $today))
            ->sortBy([['date', 'asc'], ['code', 'asc']])
            ->values();

        $awaiting = $this->awaitingApproval($bankAccountId, $method);
        $rejected = $this->rejectedToCancel($bankAccountId, $method, $today);
        $unreconciled = $this->unreconciled($bankAccountId, $today);
        $unregistered = $this->unregisteredLines($bankAccountId);

        return [
            'as_of' => $today->toDateString(),
            'totals' => [
                'unsettled_count' => $unsettled->count(),
                'unsettled_amount' => $this->sum($unsettled->pluck('amount')),
                'awaiting_approval_count' => $awaiting->count(),
                'awaiting_approval_amount' => $this->sum($awaiting->pluck('credited_amount')),
                'rejected_count' => $rejected->count(),
                'rejected_amount' => $this->sum($rejected->pluck('amount')),
                'unreconciled_count' => $unreconciled['rows']->count(),
                'unreconciled_amount' => $this->sum($unreconciled['rows']->pluck('amount')),
                'unregistered_count' => $unregistered->count(),
                'unregistered_amount' => $this->sum($unregistered->pluck('amount')),
            ],
            'unsettled_by_age' => collect(self::AGE_BUCKETS)->map(fn (array $bucket) => [
                'age' => $bucket[0],
                'age_label' => $bucket[1],
                ...$this->countAndAmount($unsettled->filter(fn (array $row) => $row['pending_days'] >= $bucket[2]
                    && ($bucket[3] === null || $row['pending_days'] <= $bucket[3]))),
            ])->values(),
            'unsettled_by_method' => $unsettled->groupBy('method')
                ->map(fn (Collection $rows, string $value) => [
                    'method' => $value,
                    'method_label' => PaymentMethod::from($value)->label(),
                    ...$this->countAndAmount($rows),
                ])->sortBy('method')->values(),
            'unsettled' => $unsettled,
            'awaiting_approval' => $awaiting,
            'rejected' => $rejected,
            'unreconciled_by_account' => $unreconciled['by_account'],
            'unreconciled' => $unreconciled['rows'],
            'unregistered_lines' => $unregistered,
        ];
    }

    /**
     * Reporte 2 (reglas 7 a 10): liquidaciones de tarjeta registradas por la fecha del documento (P-4) y gastos
     * bancarios de las acreditaciones sueltas y de lote confirmadas por la fecha de acreditación.
     */
    public function fees(CarbonInterface $from, CarbonInterface $to, ?int $cardProcessorId = null, ?int $bankAccountId = null): array
    {
        $settlements = CardSettlement::query()
            ->where('status', CardSettlementStatus::REGISTERED)
            ->whereDate('document_date', '>=', $from->toDateString())
            ->whereDate('document_date', '<=', $to->toDateString())
            ->when($cardProcessorId, fn (Builder $q) => $q->where('card_processor_id', $cardProcessorId))
            ->when($bankAccountId, fn (Builder $q) => $q->where('bank_account_id', $bankAccountId))
            ->with(['processor', 'bankAccount'])
            ->withCount('lines')
            ->orderBy('document_date')->orderBy('id')
            ->get()
            ->map(fn (CardSettlement $settlement) => [
                'card_settlement_id' => $settlement->id,
                'processor_name' => $settlement->processor?->name,
                'document_number' => $settlement->document_number,
                'stamp_number' => $settlement->stamp_number,
                'document_date' => $settlement->document_date->toDateString(),
                'credited_on' => $settlement->credited_on->toDateString(),
                'bank_account_name' => $settlement->bankAccount?->name,
                'payments_count' => $settlement->lines_count,
                ...$this->cardAmounts($settlement),
            ]);

        $charges = $this->bankCharges($from, $to, $bankAccountId);

        return [
            'period' => $this->period($from, $to),
            'totals' => [
                'card_settlements_count' => $settlements->count(),
                'gross_amount' => $this->sum($settlements->pluck('gross_amount')),
                'commission_amount' => $this->sum($settlements->pluck('commission_amount')),
                'commission_vat_amount' => $this->sum($settlements->pluck('commission_vat_amount')),
                'vat_withholding_amount' => $this->sum($settlements->pluck('vat_withholding_amount')),
                'income_withholding_amount' => $this->sum($settlements->pluck('income_withholding_amount')),
                'bank_charges_count' => $charges->count(),
                'bank_charges' => $this->sum($charges->pluck('bank_charges')),
            ],
            'by_processor' => $settlements->groupBy('processor_name')
                ->map(fn (Collection $rows, string $name) => [
                    'processor_name' => $name,
                    'card_settlements_count' => $rows->count(),
                    ...collect(self::CARD_AMOUNTS)->mapWithKeys(fn (string $key) => [$key => $this->sum($rows->pluck($key))])->all(),
                ])->sortBy('processor_name')->values(),
            'card_settlements' => $settlements->values(),
            'bank_charges_by_account' => $charges->groupBy('bank_account_name')
                ->map(fn (Collection $rows, string $name) => [
                    'bank_account_name' => $name,
                    'settlements_count' => $rows->count(),
                    'bank_charges' => $this->sum($rows->pluck('bank_charges')),
                ])->sortBy('bank_account_name')->values(),
            'bank_charges_detail' => $charges,
        ];
    }

    /**
     * Reporte 3 (reglas 11 a 13): entradas con diferencia por la fecha de acreditación, vigentes o en aprobación (P-6).
     * Las filas de detalle de una liquidación o de un lote no se repiten. `sign`: `positive` (llegó de más) o
     * `negative` (llegó de menos).
     */
    public function differences(CarbonInterface $from, CarbonInterface $to, ?int $bankAccountId = null, ?string $sign = null): array
    {
        $inPeriod = fn (Builder $q) => $q
            ->where('difference_amount', '!=', 0)
            ->whereDate('credited_on', '>=', $from->toDateString())
            ->whereDate('credited_on', '<=', $to->toDateString())
            ->when($bankAccountId, fn (Builder $q) => $q->where('bank_account_id', $bankAccountId))
            ->when($sign === 'positive', fn (Builder $q) => $q->where('difference_amount', '>', 0))
            ->when($sign === 'negative', fn (Builder $q) => $q->where('difference_amount', '<', 0));

        $standalone = PaymentSettlement::query()
            ->whereNull('card_settlement_id')
            ->whereNull('payment_batch_settlement_id')
            ->whereIn('status', [PaymentSettlementStatus::CONFIRMED, PaymentSettlementStatus::AWAITING_APPROVAL])
            ->tap($inPeriod)
            ->with(['payment.invoice', 'bankAccount'])
            ->get();
        $cards = CardSettlement::query()
            ->whereIn('status', [CardSettlementStatus::REGISTERED, CardSettlementStatus::AWAITING_APPROVAL])
            ->tap($inPeriod)
            ->with(['processor', 'bankAccount'])
            ->get();
        $batches = PaymentBatchSettlement::query()
            ->whereIn('status', [PaymentSettlementStatus::CONFIRMED, PaymentSettlementStatus::AWAITING_APPROVAL])
            ->tap($inPeriod)
            ->with(['batch.client', 'bankAccount'])
            ->get();

        $approvals = $this->approvals($standalone->concat($cards)->concat($batches));

        $rows = $standalone->map(fn (PaymentSettlement $s) => [
            ...$this->differenceRow($s, $approvals),
            'type' => ReconciliationMovementType::PAYMENT_SETTLEMENT->value,
            'type_label' => $s->payment->method->label(),
            'code' => $s->payment->receipt_number ?? $s->payment->invoice?->number,
            'reference' => $s->payment->reference,
            'payer' => $s->payment->invoice?->customer_name,
            'expected_amount' => Decimal::of($s->payment->amount, 2),
            'bank_charges' => Decimal::of($s->bank_charges, 2),
            'status' => $s->status->value,
            'status_label' => $s->status->label(),
        ])->concat($cards->map(fn (CardSettlement $s) => [
            ...$this->differenceRow($s, $approvals),
            'type' => ReconciliationMovementType::CARD_SETTLEMENT->value,
            'type_label' => 'Liquidación de tarjeta',
            'code' => $s->document_number,
            'reference' => null,
            'payer' => $s->processor?->name,
            'expected_amount' => Decimal::of($s->expected_net_amount, 2),
            'bank_charges' => '0.00',
            'status' => $s->status->value,
            'status_label' => $s->status->label(),
        ]))->concat($batches->map(fn (PaymentBatchSettlement $s) => [
            ...$this->differenceRow($s, $approvals),
            'type' => ReconciliationMovementType::PAYMENT_BATCH_SETTLEMENT->value,
            'type_label' => 'Lote de pago',
            'code' => $s->batch?->code,
            'reference' => $s->batch?->reference,
            'payer' => $s->batch?->client?->display_name,
            'expected_amount' => Decimal::of($s->batch?->transfer_amount, 2),
            'bank_charges' => Decimal::of($s->bank_charges, 2),
            'status' => $s->status->value,
            'status_label' => $s->status->label(),
        ]))->map(fn (array $row) => $this->orderDifferenceRow($row))
            ->sortBy([['credited_on', 'asc'], ['type', 'asc'], ['id', 'asc']])
            ->values();

        $positive = $rows->filter(fn (array $row) => bccomp($row['difference_amount'], '0', 2) > 0);
        $negative = $rows->filter(fn (array $row) => bccomp($row['difference_amount'], '0', 2) < 0);

        return [
            'period' => $this->period($from, $to),
            'totals' => [
                'differences_count' => $rows->count(),
                'positive_count' => $positive->count(),
                'positive_amount' => $this->sum($positive->pluck('difference_amount')),
                'negative_count' => $negative->count(),
                'negative_amount' => $this->sum($negative->pluck('difference_amount')),
                'net_amount' => $this->sum($rows->pluck('difference_amount')),
            ],
            'by_type' => collect(ReconciliationMovementType::cases())
                ->map(fn (ReconciliationMovementType $type) => $rows->where('type', $type->value))
                ->filter(fn (Collection $group) => $group->isNotEmpty())
                ->map(fn (Collection $group) => [
                    'type' => $group->first()['type'],
                    'type_label' => $group->first()['type'] === ReconciliationMovementType::PAYMENT_SETTLEMENT->value
                        ? 'Transferencia o cheque'
                        : $group->first()['type_label'],
                    'differences_count' => $group->count(),
                    'difference_amount' => $this->sum($group->pluck('difference_amount')),
                ])->values(),
            'differences' => $rows,
        ];
    }

    private function cardAmounts(CardSettlement $settlement): array
    {
        return collect(self::CARD_AMOUNTS)
            ->mapWithKeys(fn (string $key) => [$key => Decimal::of($settlement->{$key}, 2)])
            ->all();
    }

    /**
     * Cobros sueltos sin acreditación vigente (como `GET payment-settlements/pending`): los de un lote salen con su lote.
     */
    private function unsettledPayments(?PaymentMethod $method, CarbonInterface $today): Collection
    {
        return Payment::query()
            ->pendingSettlement()
            ->whereNull('payment_batch_id')
            ->when($method, fn (Builder $q) => $q->where('method', $method))
            ->with('invoice')
            ->get()
            ->map(fn (Payment $payment) => [
                'type' => 'payment',
                'type_label' => 'Cobro',
                'id' => $payment->id,
                'method' => $payment->method->value,
                'method_label' => $payment->method->label(),
                'code' => $payment->receipt_number,
                'reference' => $payment->reference,
                'payer' => $payment->invoice?->customer_name,
                'invoice_id' => $payment->invoice_id,
                'invoice_number' => $payment->invoice?->number,
                'invoices_count' => 1,
                'date' => $payment->payment_date->toDateString(),
                'amount' => Decimal::of($payment->amount, 2),
                'pending_days' => (int) $payment->payment_date->copy()->startOfDay()->diffInDays($today),
            ]);
    }

    /**
     * Lotes registrados sin acreditación vigente: una fila por lote, por el importe de la transferencia.
     */
    private function unsettledBatches(?PaymentMethod $method, CarbonInterface $today): Collection
    {
        return PaymentBatch::query()
            ->where('status', PaymentBatchStatus::REGISTERED)
            ->whereDoesntHave('settlements', fn (Builder $q) => $q->where('status', '!=', PaymentSettlementStatus::CANCELLED))
            ->when($method, fn (Builder $q) => $q->where('method', $method))
            ->with('client')
            ->withCount('payments')
            ->get()
            ->map(fn (PaymentBatch $batch) => [
                'type' => 'payment_batch',
                'type_label' => 'Lote de pago',
                'id' => $batch->id,
                'method' => $batch->method->value,
                'method_label' => $batch->method->label(),
                'code' => $batch->code,
                'reference' => $batch->reference,
                'payer' => $batch->client?->display_name,
                'invoice_id' => null,
                'invoice_number' => null,
                'invoices_count' => $batch->payments_count,
                'date' => $batch->batch_date->toDateString(),
                'amount' => Decimal::of($batch->transfer_amount, 2),
                'pending_days' => (int) $batch->batch_date->copy()->startOfDay()->diffInDays($today),
            ]);
    }

    /**
     * Acreditaciones sueltas, liquidaciones y acreditaciones de lote que esperan la aprobación de su diferencia.
     */
    private function awaitingApproval(?int $bankAccountId, ?PaymentMethod $method): Collection
    {
        $byAccount = fn (Builder $q) => $q->when($bankAccountId, fn (Builder $q) => $q->where('bank_account_id', $bankAccountId));

        $standalone = PaymentSettlement::query()
            ->where('status', PaymentSettlementStatus::AWAITING_APPROVAL)
            ->whereNull('card_settlement_id')
            ->whereNull('payment_batch_settlement_id')
            ->when($method, fn (Builder $q) => $q->whereHas('payment', fn (Builder $p) => $p->where('method', $method)))
            ->tap($byAccount)
            ->with(['payment.invoice', 'bankAccount', 'pendingApproval.requester'])
            ->get();
        $cards = $method !== null && $method !== PaymentMethod::CARD ? collect() : CardSettlement::query()
            ->where('status', CardSettlementStatus::AWAITING_APPROVAL)
            ->tap($byAccount)
            ->with(['processor', 'bankAccount', 'pendingApproval.requester'])
            ->get();
        $batches = PaymentBatchSettlement::query()
            ->where('status', PaymentSettlementStatus::AWAITING_APPROVAL)
            ->when($method, fn (Builder $q) => $q->whereHas('batch', fn (Builder $b) => $b->where('method', $method)))
            ->tap($byAccount)
            ->with(['batch.client', 'bankAccount', 'pendingApproval.requester'])
            ->get();

        $row = fn (Model $settlement, string $type, string $label, ?string $code, ?string $payer) => [
            'type' => $type,
            'type_label' => $label,
            'id' => $settlement->id,
            'code' => $code,
            'payer' => $payer,
            'bank_account_name' => $settlement->bankAccount?->name,
            'credited_on' => $settlement->credited_on?->toDateString(),
            'credited_amount' => Decimal::of($settlement->credited_amount, 2),
            'difference_amount' => Decimal::of($settlement->difference_amount, 2),
            'requested_at' => $settlement->pendingApproval?->requested_at,
            'requested_by' => $settlement->pendingApproval?->requester?->name,
        ];

        return $standalone->map(fn (PaymentSettlement $s) => $row($s, ReconciliationMovementType::PAYMENT_SETTLEMENT->value, $s->payment->method->label(), $s->payment->receipt_number ?? $s->payment->invoice?->number, $s->payment->invoice?->customer_name))
            ->concat($cards->map(fn (CardSettlement $s) => $row($s, ReconciliationMovementType::CARD_SETTLEMENT->value, 'Liquidación de tarjeta', $s->document_number, $s->processor?->name)))
            ->concat($batches->map(fn (PaymentBatchSettlement $s) => $row($s, ReconciliationMovementType::PAYMENT_BATCH_SETTLEMENT->value, 'Lote de pago', $s->batch?->code, $s->batch?->client?->display_name)))
            ->sortBy([['credited_on', 'asc'], ['type', 'asc'], ['id', 'asc']])
            ->values();
    }

    /**
     * Rechazos sin resolver: el dinero no llegó y el cobro o el lote sigue registrado hasta que el administrador lo
     * anula (reglas 6.49 y 6.50). Quien rechazó es quien cargó la acreditación rechazada.
     */
    private function rejectedToCancel(?int $bankAccountId, ?PaymentMethod $method, CarbonInterface $today): Collection
    {
        $standalone = PaymentSettlement::query()
            ->where('status', PaymentSettlementStatus::REJECTED)
            ->whereNull('payment_batch_settlement_id')
            ->whereHas('payment', fn (Builder $p) => $p->where('status', PaymentStatus::REGISTERED)
                ->when($method, fn (Builder $q) => $q->where('method', $method)))
            ->when($bankAccountId, fn (Builder $q) => $q->where('bank_account_id', $bankAccountId))
            ->with(['payment.invoice', 'bankAccount', 'creator'])
            ->get()
            ->map(fn (PaymentSettlement $s) => [
                'type' => 'payment',
                'type_label' => $s->payment->method->label(),
                'id' => $s->id,
                'payment_id' => $s->payment_id,
                'payment_batch_id' => null,
                'code' => $s->payment->receipt_number ?? $s->payment->invoice?->number,
                'payer' => $s->payment->invoice?->customer_name,
                'bank_account_name' => $s->bankAccount?->name,
                'amount' => Decimal::of($s->payment->amount, 2),
                ...$this->rejection($s, $today),
            ]);

        $batches = PaymentBatchSettlement::query()
            ->where('status', PaymentSettlementStatus::REJECTED)
            ->whereHas('batch', fn (Builder $b) => $b->where('status', PaymentBatchStatus::REGISTERED)
                ->when($method, fn (Builder $q) => $q->where('method', $method)))
            ->when($bankAccountId, fn (Builder $q) => $q->where('bank_account_id', $bankAccountId))
            ->with(['batch.client', 'bankAccount', 'creator'])
            ->get()
            ->map(fn (PaymentBatchSettlement $s) => [
                'type' => 'payment_batch',
                'type_label' => 'Lote de pago',
                'id' => $s->id,
                'payment_id' => null,
                'payment_batch_id' => $s->payment_batch_id,
                'code' => $s->batch?->code,
                'payer' => $s->batch?->client?->display_name,
                'bank_account_name' => $s->bankAccount?->name,
                'amount' => Decimal::of($s->batch?->transfer_amount, 2),
                ...$this->rejection($s, $today),
            ]);

        return $standalone->concat($batches)
            ->sortBy([['rejected_on', 'asc'], ['type', 'asc'], ['id', 'asc']])
            ->values();
    }

    private function rejection(PaymentSettlement|PaymentBatchSettlement $settlement, CarbonInterface $today): array
    {
        $rejectedOn = $settlement->created_at->copy()->startOfDay();

        return [
            'rejected_on' => $rejectedOn->toDateString(),
            'rejected_by' => $settlement->creator?->name,
            'rejection_reason' => $settlement->rejection_reason,
            'days_since_rejection' => (int) $rejectedOn->diffInDays($today),
        ];
    }

    /**
     * Movimientos del sistema sin marca en una conciliación vigente (6.51), por cuenta, sin el límite de un período.
     *
     * @return array{rows: Collection, by_account: Collection}
     */
    private function unreconciled(?int $bankAccountId, CarbonInterface $today): array
    {
        $accounts = BankAccount::query()
            ->when($bankAccountId, fn (Builder $q) => $q->whereKey($bankAccountId))
            ->orderBy('name')
            ->get();

        $rows = collect();
        $byAccount = collect();

        foreach ($accounts as $account) {
            $movements = DB::query()
                ->fromSub($this->reconciliationService->movementsQuery($account->id, $today, null), 'movements')
                ->orderBy('credited_on')->orderBy('type')->orderBy('id')
                ->get();

            if ($movements->isEmpty()) {
                continue;
            }

            $described = $this->reconciliationService->describe($movements->map(fn (object $m) => ['type' => $m->type, 'id' => (int) $m->id]));
            $accountRows = $movements->map(function (object $movement) use ($account, $described, $today) {
                $key = "{$movement->type}:{$movement->id}";
                $creditedOn = Carbon::parse($movement->credited_on)->startOfDay();

                return [
                    ...($described[$key] ?? ['type' => $movement->type, 'id' => (int) $movement->id]),
                    'bank_account_id' => $account->id,
                    'bank_account_name' => $account->name,
                    'credited_on' => $creditedOn->toDateString(),
                    'amount' => Decimal::of($movement->amount, 2),
                    'days_unreconciled' => (int) $creditedOn->diffInDays($today),
                ];
            });

            $lastClosed = BankReconciliation::query()
                ->where('bank_account_id', $account->id)
                ->where('status', BankReconciliationStatus::CLOSED)
                ->max('period_end');

            $rows = $rows->concat($accountRows);
            $byAccount->push([
                'bank_account_id' => $account->id,
                'bank_account_name' => $account->name,
                ...$this->countAndAmount($accountRows),
                'oldest_credited_on' => $accountRows->first()['credited_on'],
                'last_reconciled_until' => $lastClosed === null ? null : Carbon::parse($lastClosed)->toDateString(),
            ]);
        }

        return ['rows' => $rows->values(), 'by_account' => $byAccount];
    }

    /**
     * Partidas del extracto sin registro de las conciliaciones vigentes, abiertas y cerradas (P-5).
     */
    private function unregisteredLines(?int $bankAccountId): Collection
    {
        return BankReconciliationUnregisteredLine::query()
            ->whereHas('reconciliation', fn (Builder $q) => $q->current()
                ->when($bankAccountId, fn (Builder $q) => $q->where('bank_account_id', $bankAccountId)))
            ->with('reconciliation.bankAccount')
            ->orderBy('statement_date')->orderBy('id')
            ->get()
            ->map(fn (BankReconciliationUnregisteredLine $line) => [
                'id' => $line->id,
                'bank_reconciliation_id' => $line->bank_reconciliation_id,
                'bank_account_name' => $line->reconciliation->bankAccount?->name,
                'reconciliation_period' => $line->reconciliation->period_start->toDateString().' a '.$line->reconciliation->period_end->toDateString(),
                'reconciliation_status' => $line->reconciliation->status->value,
                'reconciliation_status_label' => $line->reconciliation->status->label(),
                'statement_date' => $line->statement_date->toDateString(),
                'description' => $line->description,
                'amount' => Decimal::of($line->amount, 2),
            ]);
    }

    /**
     * Gastos bancarios (C4-D01) de las acreditaciones sueltas y de lote confirmadas, por la fecha de acreditación.
     */
    private function bankCharges(CarbonInterface $from, CarbonInterface $to, ?int $bankAccountId): Collection
    {
        $scope = fn (Builder $q) => $q
            ->where('status', PaymentSettlementStatus::CONFIRMED)
            ->where('bank_charges', '>', 0)
            ->whereDate('credited_on', '>=', $from->toDateString())
            ->whereDate('credited_on', '<=', $to->toDateString())
            ->when($bankAccountId, fn (Builder $q) => $q->where('bank_account_id', $bankAccountId));

        $standalone = PaymentSettlement::query()
            ->whereNull('card_settlement_id')
            ->whereNull('payment_batch_settlement_id')
            ->tap($scope)
            ->with(['payment.invoice', 'bankAccount'])
            ->get()
            ->map(fn (PaymentSettlement $s) => [
                'type' => ReconciliationMovementType::PAYMENT_SETTLEMENT->value,
                'type_label' => $s->payment->method->label(),
                'id' => $s->id,
                'credited_on' => $s->credited_on->toDateString(),
                'bank_account_name' => $s->bankAccount?->name,
                'code' => $s->payment->receipt_number ?? $s->payment->invoice?->number,
                'payer' => $s->payment->invoice?->customer_name,
                'bank_charges' => Decimal::of($s->bank_charges, 2),
            ]);

        $batches = PaymentBatchSettlement::query()
            ->tap($scope)
            ->with(['batch.client', 'bankAccount'])
            ->get()
            ->map(fn (PaymentBatchSettlement $s) => [
                'type' => ReconciliationMovementType::PAYMENT_BATCH_SETTLEMENT->value,
                'type_label' => 'Lote de pago',
                'id' => $s->id,
                'credited_on' => $s->credited_on->toDateString(),
                'bank_account_name' => $s->bankAccount?->name,
                'code' => $s->batch?->code,
                'payer' => $s->batch?->client?->display_name,
                'bank_charges' => Decimal::of($s->bank_charges, 2),
            ]);

        return $standalone->concat($batches)
            ->sortBy([['credited_on', 'asc'], ['type', 'asc'], ['id', 'asc']])
            ->values();
    }

    /**
     * Última solicitud de SEG-04 de cada entrada (pedida, aprobada o pendiente), indexada por "clase:id".
     *
     * @param  Collection<int, Model>  $settlements
     * @return Collection<string, OperationApproval>
     */
    private function approvals(Collection $settlements): Collection
    {
        if ($settlements->isEmpty()) {
            return collect();
        }

        return OperationApproval::query()
            ->whereIn('status', [OperationApprovalStatus::APPROVED, OperationApprovalStatus::PENDING])
            ->where(function (Builder $q) use ($settlements) {
                foreach ($settlements->groupBy(fn (Model $s) => $s->getMorphClass()) as $class => $group) {
                    $q->orWhere(fn (Builder $q) => $q->where('approvable_type', $class)->whereIn('approvable_id', $group->pluck('id')));
                }
            })
            ->with(['requester', 'decider'])
            ->orderBy('id')
            ->get()
            ->keyBy(fn (OperationApproval $approval) => "{$approval->approvable_type}:{$approval->approvable_id}");
    }

    private function differenceRow(PaymentSettlement|CardSettlement|PaymentBatchSettlement $settlement, Collection $approvals): array
    {
        $approval = $approvals->get("{$settlement->getMorphClass()}:{$settlement->id}");
        $approved = $approval?->status === OperationApprovalStatus::APPROVED;

        return [
            'id' => $settlement->id,
            'credited_on' => $settlement->credited_on->toDateString(),
            'bank_account_name' => $settlement->bankAccount?->name,
            'credited_amount' => Decimal::of($settlement->credited_amount, 2),
            'difference_amount' => Decimal::of($settlement->difference_amount, 2),
            'difference_reason' => $settlement->difference_reason,
            'requested_by' => $approval?->requester?->name,
            'approved_by' => $approved ? $approval->decider?->name : null,
        ];
    }

    /**
     * Orden de las columnas de una diferencia (el mismo en JSON, CSV y PDF).
     */
    private function orderDifferenceRow(array $row): array
    {
        $order = ['id', 'credited_on', 'type', 'type_label', 'code', 'reference', 'payer', 'bank_account_name',
            'expected_amount', 'credited_amount', 'bank_charges', 'difference_amount', 'difference_reason', 'status',
            'status_label', 'requested_by', 'approved_by'];

        return array_merge(array_flip($order), array_intersect_key($row, array_flip($order)));
    }

    /**
     * @return array{count: int, amount: string}
     */
    private function countAndAmount(Collection $rows): array
    {
        return ['count' => $rows->count(), 'amount' => $this->sum($rows->pluck('amount'))];
    }

    private function sum(Collection $values): string
    {
        return $values->reduce(fn (string $sum, $value) => bcadd($sum, (string) ($value ?? '0'), 2), '0.00');
    }

    private function period(CarbonInterface $from, CarbonInterface $to): array
    {
        return ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()];
    }
}
