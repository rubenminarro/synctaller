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
use App\Enums\PaymentStatus;
use App\Enums\WithholdingStatus;
use App\Enums\WorkOrderStatus;
use App\Models\Budget;
use App\Models\Claim;
use App\Models\Client;
use App\Models\Insurer;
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

    /** Siniestros o facturas que se leen juntos: acota la memoria sin volver a una consulta por siniestro (R-5). */
    private const CHUNK = 500;

    public function __construct(
        protected ClaimSummaryService $claimSummary,
        protected ReportService $reports
    ) {}

    public function report(CarbonInterface $from, CarbonInterface $to, ?int $insurerId, bool $withEconomics): array
    {
        $claimRows = $this->claimSummary->claimRows($from, $to, $insurerId, null);
        $authorizations = $this->authorizationsByClaim($claimRows->pluck('claim'));
        $collections = $this->collectionByInvoice($claimRows->pluck('insurer_invoice_ids')->flatten()->unique());
        // Las mediciones de cada siniestro, una vez por reporte: sirven a su aseguradora y a los totales.
        $rows = $claimRows->map(fn (array $row) => [
            ...$row['row'],
            'claim' => $row['claim'],
            'authorizations' => $authorizations[$row['claim']->id],
            'collections' => array_intersect_key($collections, array_flip($row['insurer_invoice_ids'])),
        ]);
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
        $authorization = $this->authorizationTimes($rows->pluck('authorizations'));
        $collection = $this->collectionDays($rows->pluck('collections'));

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
     *
     * @param  Collection<int, array{days: int[], without_data: int}>  $measures  las de authorizationsByClaim()
     */
    private function authorizationTimes(Collection $measures): array
    {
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
     * Las mediciones de cada siniestro, por id.
     *
     * @param  Collection<int, Claim>  $claims
     * @return array<int, array{days: int[], without_data: int}>
     */
    private function authorizationsByClaim(Collection $claims): array
    {
        $measures = [];

        foreach ($claims->chunk(self::CHUNK) as $chunk) {
            $budgets = Budget::whereIn('reception_id', $chunk->pluck('reception_id')->unique())
                ->where('status', '!=', BudgetStatus::CANCELLED)
                ->whereHas('items', fn ($q) => $q->where('responsibility', BudgetItemResponsibility::INSURER))
                ->with(['insurerAuthorizations' => fn ($q) => $q->where('version', 1)])
                ->orderBy('id')
                ->get()
                ->groupBy('reception_id');

            foreach ($chunk as $claim) {
                $measures[$claim->id] = ['days' => [], 'without_data' => 0];

                foreach ($budgets[$claim->reception_id] ?? [] as $budget) {
                    $first = $budget->insurerAuthorizations->firstWhere('claim_id', $claim->id);

                    if ($budget->insurer_sent_at === null || $first === null) {
                        $measures[$claim->id]['without_data']++;

                        continue;
                    }

                    $measures[$claim->id]['days'][] = (int) $budget->insurer_sent_at->copy()->startOfDay()->diffInDays($first->decided_at->copy()->startOfDay());
                }
            }
        }

        return $measures;
    }

    /**
     * Regla 21 (P-8): de las facturas emitidas a la aseguradora por los siniestros, las saldadas miden los días entre
     * la emisión y el último cobro, retención, nota de crédito o aplicación de saldo vigente; las que tienen saldo se
     * cuentan aparte, con su atraso máximo (como reports/receivables).
     *
     * @param  Collection<int, array<int, array{days: ?int, overdue: ?int}>>  $collections  las de collectionByInvoice(), por siniestro
     */
    private function collectionDays(Collection $collections): array
    {
        // Por id de factura: la de dos siniestros de la misma recepción cuenta una vez.
        $invoices = [];

        foreach ($collections as $claimInvoices) {
            $invoices += $claimInvoices;
        }

        $days = collect($invoices)->pluck('days')->whereNotNull();
        $unsettled = collect($invoices)->pluck('overdue')->whereNotNull();

        return [
            'collection_measured_count' => $days->count(),
            'collection_average_days' => $this->average($days),
            'unsettled_invoices_count' => $unsettled->count(),
            'unsettled_max_days_overdue' => $unsettled->max(),
        ];
    }

    /**
     * La medición de cada factura, por id: los días de cobro de una saldada (null sin ningún documento vigente) o el atraso
     * de una con saldo.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, array{days: ?int, overdue: ?int}>
     */
    private function collectionByInvoice(Collection $ids): array
    {
        $measures = [];
        $today = now()->startOfDay();

        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            $invoices = Invoice::whereIn('id', $chunk)
                ->with(['payments', 'creditNotes', 'withholdings', 'creditApplications', 'generatedCredits'])
                ->get();

            foreach ($invoices as $invoice) {
                if (bccomp($invoice->balance(), '0', 2) > 0) {
                    $due = $invoice->condition === InvoiceCondition::CREDIT && $invoice->due_date ? $invoice->due_date : $invoice->issue_date;
                    $measures[$invoice->id] = ['days' => null, 'overdue' => $due->lt($today) ? (int) $due->diffInDays($today) : 0];

                    continue;
                }

                $settledOn = $this->settledOn($invoice);
                $measures[$invoice->id] = [
                    'days' => $settledOn === null ? null : max(0, (int) $invoice->issue_date->copy()->startOfDay()->diffInDays($settledOn)),
                    'overdue' => null,
                ];
            }
        }

        return $measures;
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
        $insurerByClaim = $groups->flatten(1)->pluck('claim')->pluck('insurer_id', 'id');
        // Una sola lectura para todas las aseguradoras (R-5).
        $items = InsurerAuthorizationItem::query()
            ->whereIn('decision', [InsurerAuthorizationDecision::PARTIAL, InsurerAuthorizationDecision::NOT_COVERED])
            ->whereHas('authorization', fn ($q) => $q
                ->whereIn('claim_id', $insurerByClaim->keys())
                ->where('status', InsurerAuthorizationStatus::CURRENT)
                ->whereHas('budget', fn ($b) => $b->where('status', '!=', BudgetStatus::CANCELLED)))
            ->with('authorization')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (InsurerAuthorizationItem $item) => $insurerByClaim[$item->authorization->claim_id]);

        $byInsurer = $groups->flatMap(function (Collection $group, int $insurerId) use ($insurers, $items) {
            return $this->byReason($items[$insurerId] ?? collect())->map(fn (array $row) => [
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
        $all = $this->reports->receivablesByClient(InvoiceRecipientType::INSURER);
        $clientIds = $all['clients']->pluck('client_id');
        $insurers = Insurer::withTrashed()
            ->whereIn('client_id', $clientIds)
            ->orderByRaw('deleted_at is null desc')
            ->orderByDesc('id')
            ->get()
            ->unique('client_id')
            ->keyBy('client_id');
        $clients = Client::withTrashed()->whereIn('id', $clientIds)->get()->keyBy('id');
        $insurers->each(fn (Insurer $insurer) => $insurer->setRelation('client', $clients[$insurer->client_id] ?? null));

        $rows = $all['clients']
            ->filter(fn (array $row) => isset($insurers[$row['client_id']]))
            ->filter(fn (array $row) => ! $insurerId || $insurers[$row['client_id']]->id === $insurerId)
            ->map(fn (array $row) => [
                ...$this->insurerColumns($insurers[$row['client_id']]),
                ...$row['totals'],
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
        // Una sola lectura para todas las aseguradoras (R-5). Las OT de una recepción cuentan una vez en cada una.
        $receptionIds = fn (Collection $rows) => $rows->pluck('claim')->pluck('reception_id')->unique();
        $all = WorkOrder::whereIn('reception_id', $receptionIds($groups->flatten(1)))
            ->where('status', '!=', WorkOrderStatus::CANCELLED)
            ->with('closing')
            ->get();
        $byReception = $all->toBase()->groupBy('reception_id');

        return [
            'totals' => $this->economics($all),
            'insurers' => $groups
                ->map(fn (Collection $group, int $id) => [
                    'insurer_id' => $id,
                    'insurer_name' => $insurers[$id]->client?->display_name,
                    ...$this->economics($receptionIds($group)->flatMap(fn (int $receptionId) => $byReception[$receptionId] ?? [])),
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
