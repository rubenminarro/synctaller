<?php

namespace App\Services;

use App\Enums\BudgetItemResponsibility;
use App\Enums\BudgetStatus;
use App\Enums\ClaimStatus;
use App\Enums\CreditNoteStatus;
use App\Enums\InsurerAuthorizationDecision;
use App\Enums\InsurerAuthorizationStatus;
use App\Enums\InsurerRejectionReason;
use App\Enums\InvoiceCondition;
use App\Enums\InvoiceRecipientType;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\WithholdingStatus;
use App\Enums\WorkOrderStatus;
use App\Models\Budget;
use App\Models\Claim;
use App\Models\Client;
use App\Models\Insurer;
use App\Models\InsurerAuthorization;
use App\Models\InsurerAuthorizationItem;
use App\Models\Invoice;
use App\Models\WorkOrder;
use App\Support\Decimal;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Reporte de aseguradoras (ASE-03, docs/diseno-ase.md, reglas 15 a 24): por aseguradora, los siniestros con la fecha
 * del siniestro en el período. No tiene cálculos propios de dinero: los montos son la suma de las filas de
 * `reports/claims` y el bloque a hoy sale de `reports/receivables`, así que los totales coinciden con esos reportes.
 *
 *   totals / insurers           volumen, montos (sin IVA lo presupuestado y autorizado; con IVA lo facturado, cobrado
 *                               y pendiente), tiempo de autorización y días de cobro
 *   rejection_reasons           líneas rechazadas o ajustadas por motivo, en total y por aseguradora
 *   receivables_as_of_today     saldo, vencido y antigüedad de cada aseguradora a hoy (no depende del período)
 *   profitability               venta, costo y margen de las OT (sin IVA), solo con work-orders.view-economics
 *
 * Solo lectura.
 */
class InsurerReportService
{
    /** Montos que se suman de las filas de reports/claims. */
    private const AMOUNTS = ['budgeted_insurer', 'authorized_total', 'invoiced_insurer', 'collected_insurer', 'balance_insurer'];

    /** @var array<int, array{days: int[], without_data: int}> mediciones de autorización por siniestro */
    private array $authorizationsByClaim = [];

    /** @var array<int, int[]> facturas emitidas a la aseguradora por siniestro */
    private array $invoicesByClaim = [];

    public function __construct(
        protected ClaimSummaryService $claimSummary,
        protected ReportService $reports
    ) {}

    public function report(CarbonInterface $from, CarbonInterface $to, ?int $insurerId, bool $withEconomics): array
    {
        $this->authorizationsByClaim = [];
        $this->invoicesByClaim = [];
        $claimRows = collect($this->claimSummary->report($from, $to, $insurerId, null)['claims']);
        $claims = Claim::whereIn('id', $claimRows->pluck('claim_id'))->get()->keyBy('id');
        $rows = $claimRows->map(fn (array $row) => [...$row, 'claim' => $claims[$row['claim_id']]]);
        $groups = $rows->groupBy(fn (array $row) => $row['claim']->insurer_id);
        $insurers = $this->insurers($groups->keys());

        $byInsurer = $groups
            ->map(fn (Collection $group, int $id) => [...$this->insurerColumns($insurers[$id]), ...$this->metrics($group)])
            ->sortBy(fn (array $row) => mb_strtolower((string) $row['insurer_name']))
            ->values();

        $reasons = $this->rejectionReasons($groups, $insurers);

        $report = [
            'period' => ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()],
            'totals' => ['insurers_count' => $byInsurer->count(), ...$this->metrics($rows)],
            'insurers' => $byInsurer,
            'rejection_reasons' => $reasons['totals'],
            'rejection_reasons_by_insurer' => $reasons['by_insurer'],
            'receivables_as_of_today' => $this->receivables($insurerId),
        ];

        if ($withEconomics) {
            $report['profitability'] = $this->profitability($groups, $insurers);
        }

        return $report;
    }

    /**
     * Las aseguradoras de los siniestros, también inactivas o eliminadas, con el nombre de su cliente.
     *
     * @return Collection<int, Insurer>
     */
    private function insurers(Collection $ids): Collection
    {
        $insurers = Insurer::withTrashed()->whereIn('id', $ids)->get()->keyBy('id');
        $clients = Client::withTrashed()->whereIn('id', $insurers->pluck('client_id'))->get()->keyBy('id');

        return $insurers->each(fn (Insurer $insurer) => $insurer->setRelation('client', $clients[$insurer->client_id] ?? null));
    }

    private function insurerColumns(Insurer $insurer): array
    {
        return [
            'insurer_id' => $insurer->id,
            'insurer_code' => $insurer->code,
            'insurer_name' => $insurer->client?->display_name,
            'insurer_status' => $insurer->trashed() ? 'Eliminada' : $insurer->status->label(),
            'payment_term_days' => $insurer->payment_term_days,
        ];
    }

    /**
     * Volumen, montos, tiempo de autorización y días de cobro de un grupo de filas de reports/claims.
     */
    private function metrics(Collection $rows): array
    {
        $status = fn (ClaimStatus $status) => $rows->filter(fn (array $row) => $row['claim']->status === $status)->count();
        $amounts = collect(self::AMOUNTS)->mapWithKeys(fn (string $key) => [$key => $this->sum($rows->pluck($key))])->all();
        $authorization = $this->authorizationTimes($rows->pluck('claim'));
        $collection = $this->collectionDays($rows->pluck('claim'));

        return [
            'claims_count' => $rows->count(),
            'open_claims_count' => $status(ClaimStatus::OPEN),
            'closed_claims_count' => $status(ClaimStatus::CLOSED),
            'cancelled_claims_count' => $status(ClaimStatus::CANCELLED),
            'budgeted_insurer' => $amounts['budgeted_insurer'],
            'authorized_total' => $amounts['authorized_total'],
            'authorized_percentage' => $this->percentage($amounts['authorized_total'], $amounts['budgeted_insurer']),
            'authorization_difference' => bcsub($amounts['budgeted_insurer'], $amounts['authorized_total'], 2),
            'invoiced_insurer' => $amounts['invoiced_insurer'],
            'collected_insurer' => $amounts['collected_insurer'],
            'balance_insurer' => $amounts['balance_insurer'],
            ...$authorization,
            ...$collection,
        ];
    }

    /**
     * Regla 19 (P-7): días corridos del envío a la aseguradora a la decisión de la autorización versión 1, por cada
     * presupuesto vigente con líneas de la aseguradora. Sin fecha de envío o sin respuesta: "sin dato", nunca cero.
     */
    private function authorizationTimes(Collection $claims): array
    {
        $measures = $claims->map(fn (Claim $claim) => $this->claimAuthorizations($claim));
        $days = $measures->flatMap(fn (array $measure) => $measure['days']);

        return [
            'authorization_measured_count' => $days->count(),
            'authorization_without_data_count' => $measures->sum('without_data'),
            'authorization_average_days' => $this->average($days),
            'authorization_min_days' => $days->min(),
            'authorization_max_days' => $days->max(),
        ];
    }

    /**
     * Las mediciones de un siniestro, una vez por reporte (sirven a su aseguradora y a los totales).
     *
     * @return array{days: int[], without_data: int}
     */
    private function claimAuthorizations(Claim $claim): array
    {
        if (isset($this->authorizationsByClaim[$claim->id])) {
            return $this->authorizationsByClaim[$claim->id];
        }

        $days = [];
        $withoutData = 0;
        $budgets = Budget::where('reception_id', $claim->reception_id)
            ->where('status', '!=', BudgetStatus::CANCELLED)
            ->whereHas('items', fn ($q) => $q->where('responsibility', BudgetItemResponsibility::INSURER))
            ->get();

        foreach ($budgets as $budget) {
            $first = InsurerAuthorization::where('budget_id', $budget->id)
                ->where('claim_id', $claim->id)
                ->where('version', 1)
                ->first();

            if ($budget->insurer_sent_at === null || $first === null) {
                $withoutData++;

                continue;
            }

            $days[] = (int) $budget->insurer_sent_at->copy()->startOfDay()->diffInDays($first->decided_at->copy()->startOfDay());
        }

        return $this->authorizationsByClaim[$claim->id] = ['days' => $days, 'without_data' => $withoutData];
    }

    /**
     * Regla 21 (P-8): de las facturas emitidas a la aseguradora por los siniestros, las saldadas miden los días entre
     * la emisión y el último cobro, retención, nota de crédito o aplicación de saldo vigente; las que tienen saldo se
     * cuentan aparte, con su atraso máximo (como reports/receivables).
     */
    private function collectionDays(Collection $claims): array
    {
        $days = collect();
        $unsettled = collect();
        $today = now()->startOfDay();

        foreach ($this->insurerInvoices($claims) as $invoice) {
            if (bccomp($invoice->balance(), '0', 2) > 0) {
                $due = $invoice->condition === InvoiceCondition::CREDIT && $invoice->due_date ? $invoice->due_date : $invoice->issue_date;
                $unsettled->push($due->lt($today) ? (int) $due->diffInDays($today) : 0);

                continue;
            }

            $settledOn = $this->settledOn($invoice);

            if ($settledOn !== null) {
                $days->push(max(0, (int) $invoice->issue_date->copy()->startOfDay()->diffInDays($settledOn)));
            }
        }

        return [
            'collection_measured_count' => $days->count(),
            'collection_average_days' => $this->average($days),
            'unsettled_invoices_count' => $unsettled->count(),
            'unsettled_max_days_overdue' => $unsettled->max(),
        ];
    }

    /**
     * Facturas emitidas a la aseguradora de cada siniestro: las del bloque de facturación de su resumen (sin repetir).
     *
     * @return Collection<int, Invoice>
     */
    private function insurerInvoices(Collection $claims): Collection
    {
        $ids = $claims
            ->flatMap(fn (Claim $claim) => $this->invoicesByClaim[$claim->id] ??= collect($this->claimSummary->summary($claim, [ClaimSummaryService::BILLING])['billing']['invoices'])
                ->where('recipient_type', InvoiceRecipientType::INSURER->value)
                ->where('status', InvoiceStatus::ISSUED->value)
                ->pluck('invoice_id')
                ->all())
            ->unique();

        return Invoice::whereIn('id', $ids)
            ->with(['payments', 'creditNotes', 'withholdings', 'creditApplications', 'generatedCredits'])
            ->orderBy('id')
            ->get();
    }

    private function settledOn(Invoice $invoice): ?CarbonInterface
    {
        $dates = collect()
            ->merge($invoice->payments->where('status', PaymentStatus::REGISTERED)->pluck('payment_date'))
            ->merge($invoice->creditNotes->where('status', CreditNoteStatus::REGISTERED)->pluck('issue_date'))
            ->merge($invoice->withholdings->where('status', WithholdingStatus::REGISTERED)->pluck('withholding_date'))
            ->merge($invoice->creditApplications->where('status', PaymentStatus::REGISTERED)->pluck('application_date'))
            ->filter()
            ->map(fn ($date) => Carbon::parse($date)->startOfDay());

        return $dates->isEmpty() ? null : $dates->max();
    }

    /**
     * Regla 20: líneas no cubiertas o parciales de las autorizaciones vigentes de los siniestros (presupuestos no
     * cancelados), por motivo; las anteriores a SIN-03 sin motivo van como "Sin motivo registrado".
     */
    private function rejectionReasons(Collection $groups, Collection $insurers): array
    {
        $byInsurer = $groups->flatMap(function (Collection $group, int $insurerId) use ($insurers) {
            $items = InsurerAuthorizationItem::query()
                ->whereIn('decision', [InsurerAuthorizationDecision::PARTIAL, InsurerAuthorizationDecision::NOT_COVERED])
                ->whereHas('authorization', fn ($q) => $q
                    ->whereIn('claim_id', $group->pluck('claim_id'))
                    ->where('status', InsurerAuthorizationStatus::CURRENT)
                    ->whereHas('budget', fn ($b) => $b->where('status', '!=', BudgetStatus::CANCELLED)))
                ->get();

            return $this->byReason($items)->map(fn (array $row) => [
                'insurer_id' => $insurerId,
                'insurer_name' => $insurers[$insurerId]->client?->display_name,
                ...$row,
            ]);
        });

        $totals = $byInsurer
            ->groupBy('reason')
            ->map(fn (Collection $rows) => [
                'reason' => $rows->first()['reason'],
                'reason_label' => $rows->first()['reason_label'],
                'lines_count' => $rows->sum('lines_count'),
                'budgeted_total' => $this->sum($rows->pluck('budgeted_total')),
            ]);

        return [
            'totals' => $this->sortReasons($totals)->values(),
            'by_insurer' => $byInsurer
                ->sortBy(fn (array $row) => [mb_strtolower((string) $row['insurer_name']), $this->reasonOrder($row['reason'])])
                ->values(),
        ];
    }

    private function byReason(Collection $items): Collection
    {
        return $this->sortReasons($items
            ->groupBy(fn (InsurerAuthorizationItem $item) => $item->rejection_reason?->value ?? '')
            ->map(fn (Collection $lines) => [
                'reason' => $lines->first()->rejection_reason?->value,
                'reason_label' => $lines->first()->rejection_reason?->label() ?? 'Sin motivo registrado',
                'lines_count' => $lines->count(),
                'budgeted_total' => $this->sum($lines->pluck('budgeted_total')),
            ]))
            ->values();
    }

    private function sortReasons(Collection $rows): Collection
    {
        return $rows->sortBy(fn (array $row) => $this->reasonOrder($row['reason']));
    }

    /** Orden del enum; sin motivo, al final. */
    private function reasonOrder(?string $reason): int
    {
        $index = array_search($reason, array_column(InsurerRejectionReason::cases(), 'value'), true);

        return $index === false ? PHP_INT_MAX : $index;
    }

    /**
     * Regla 22: el bloque de cuentas por cobrar a hoy de reports/receivables con recipient_type=insurer, por
     * aseguradora. Con insurer_id, solo esa.
     */
    private function receivables(?int $insurerId): array
    {
        $all = $this->reports->receivables(InvoiceRecipientType::INSURER);
        $clientIds = collect($all['clients'])->pluck('client_id');
        $insurers = Insurer::withTrashed()
            ->whereIn('client_id', $clientIds)
            ->orderByRaw('deleted_at is null desc')
            ->orderByDesc('id')
            ->get()
            ->unique('client_id')
            ->keyBy('client_id');
        $clients = Client::withTrashed()->whereIn('id', $clientIds)->get()->keyBy('id');
        $insurers->each(fn (Insurer $insurer) => $insurer->setRelation('client', $clients[$insurer->client_id] ?? null));

        $rows = collect($all['clients'])
            ->filter(fn (array $row) => isset($insurers[$row['client_id']]))
            ->filter(fn (array $row) => ! $insurerId || $insurers[$row['client_id']]->id === $insurerId)
            ->map(fn (array $row) => [
                ...$this->insurerColumns($insurers[$row['client_id']]),
                ...$this->reports->receivables(null, $row['client_id'])['totals'],
                'max_days_overdue' => $row['max_days_overdue'],
            ])
            ->values();

        $keys = ['balance', 'overdue', 'not_overdue', 'days_1_30', 'days_31_60', 'days_61_90', 'days_over_90'];

        return [
            'as_of' => $all['as_of'],
            'totals' => $insurerId
                ? ['invoices_count' => $rows->sum('invoices_count'), ...collect($keys)->mapWithKeys(fn ($key) => [$key => $this->sum($rows->pluck($key))])->all()]
                : $all['totals'],
            'insurers' => $rows,
        ];
    }

    /**
     * Regla 23 (P-9): la rentabilidad de las OT enteras de los siniestros (cierre económico, sin IVA).
     */
    private function profitability(Collection $groups, Collection $insurers): array
    {
        $workOrders = fn (Collection $rows) => WorkOrder::whereIn('reception_id', $rows->pluck('claim')->pluck('reception_id'))
            ->where('status', '!=', WorkOrderStatus::CANCELLED)
            ->with('closing')
            ->get();

        $all = $workOrders($groups->flatten(1));

        return [
            'totals' => $this->economics($all),
            'insurers' => $groups
                ->map(fn (Collection $group, int $id) => [
                    'insurer_id' => $id,
                    'insurer_name' => $insurers[$id]->client?->display_name,
                    ...$this->economics($workOrders($group)),
                ])
                ->sortBy(fn (array $row) => mb_strtolower((string) $row['insurer_name']))
                ->values(),
        ];
    }

    private function economics(Collection $workOrders): array
    {
        $closings = $workOrders->pluck('closing')->filter();
        $sale = $this->sum($closings->pluck('sale_total'));
        $margin = $this->sum($closings->pluck('gross_margin'));

        return [
            'work_orders_count' => $workOrders->count(),
            'sale_total' => $sale,
            'cost_total' => $this->sum($closings->pluck('cost_total')),
            'gross_margin' => $margin,
            'margin_percentage' => $this->percentage($margin, $sale),
            'without_closing_count' => $workOrders->count() - $closings->count(),
            'incomplete_cost_count' => $closings->where('is_cost_complete', false)->count(),
        ];
    }

    /** part ÷ whole × 100, con 2 decimales; null si whole es cero. */
    private function percentage(string $part, string $whole): ?string
    {
        return bccomp($whole, '0', 2) > 0 ? Decimal::round(bcdiv(bcmul($part, '100', 8), $whole, 8), 2) : null;
    }

    /** Promedio con 1 decimal; null sin valores ("sin dato"). */
    private function average(Collection $values): ?string
    {
        return $values->isEmpty() ? null : Decimal::round(bcdiv((string) $values->sum(), (string) $values->count(), 8), 1);
    }

    private function sum(Collection $values): string
    {
        return $values->reduce(fn (string $sum, $value) => bcadd($sum, (string) ($value ?? '0'), 2), '0.00');
    }
}
