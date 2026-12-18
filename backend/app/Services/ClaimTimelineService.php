<?php

namespace App\Services;

use App\Enums\AllocationPortionType;
use App\Enums\BudgetStatus;
use App\Enums\ClaimTimelineCategory;
use App\Enums\InsurerAuthorizationDecision;
use App\Enums\WorkOrderStatus;
use App\Models\Budget;
use App\Models\Claim;
use App\Models\ClaimDocument;
use App\Models\ClaimRequirementCheck;
use App\Models\ClaimStageEvent;
use App\Models\InsurerAuthorization;
use App\Models\Invoice;
use App\Models\User;
use App\Models\VehicleDelivery;
use App\Models\WorkOrder;
use App\Models\WorkOrderAllocation;
use App\Support\Decimal;
use App\Support\Format;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Línea de tiempo del siniestro (SIN-04, reglas 6.47): lo que pasó con el siniestro, del hecho más reciente al más
 * antiguo. Se deriva al consultar de los datos que ya existen (P-1): no registra nada. Cada categoría se arma solo si
 * quien consulta tiene su permiso, y los enlaces a los documentos, solo con el permiso de su detalle.
 *
 * Un evento con fecha sin hora (`occurred_at` en null) se ordena dentro del día por el momento en que se registró el
 * dato (regla 4).
 */
class ClaimTimelineService
{
    /** @var array<int, array<string, mixed>> */
    private array $events = [];

    private User $viewer;

    /**
     * @return array{categories: array<int, array{value: string, label: string}>, events: array<int, array<string, mixed>>}
     */
    public function timeline(Claim $claim, User $viewer): array
    {
        $this->events = [];
        $this->viewer = $viewer;

        $categories = collect(ClaimTimelineCategory::cases())
            ->filter(fn (ClaimTimelineCategory $category) => $viewer->can($category->permission()))
            ->values();
        $visible = fn (ClaimTimelineCategory $category) => $categories->contains($category);

        // Las OT de la recepción, salvo las canceladas, como en el resumen del siniestro (M11).
        $workOrders = WorkOrder::where('reception_id', $claim->reception_id)
            ->where('status', '!=', WorkOrderStatus::CANCELLED)
            ->orderBy('id')
            ->get();

        $claim->loadMissing('insurer.client');

        if ($visible(ClaimTimelineCategory::CLAIM)) {
            $this->claimEvents($claim);
        }
        if ($visible(ClaimTimelineCategory::STAGE)) {
            $this->stageEvents($claim);
        }
        if ($visible(ClaimTimelineCategory::BUDGET)) {
            $this->budgetEvents($claim);
        }
        if ($visible(ClaimTimelineCategory::AUTHORIZATION)) {
            $this->authorizationEvents($claim);
        }
        if ($visible(ClaimTimelineCategory::DOCUMENT)) {
            $this->documentEvents($claim);
        }
        if ($visible(ClaimTimelineCategory::REQUIREMENT)) {
            $this->requirementEvents($claim);
        }
        if ($visible(ClaimTimelineCategory::WORK_ORDER)) {
            $this->workOrderEvents($workOrders);
        }
        if ($visible(ClaimTimelineCategory::ALLOCATION)) {
            $this->allocationEvents($claim);
        }
        if ($visible(ClaimTimelineCategory::INVOICE) || $visible(ClaimTimelineCategory::PAYMENT)) {
            $this->billingEvents($claim, $workOrders, $visible(ClaimTimelineCategory::INVOICE), $visible(ClaimTimelineCategory::PAYMENT));
        }

        return [
            'categories' => $categories->map(fn (ClaimTimelineCategory $c) => ['value' => $c->value, 'label' => $c->label()])->all(),
            'events' => $this->sorted(),
        ];
    }

    private function claimEvents(Claim $claim): void
    {
        $category = ClaimTimelineCategory::CLAIM;

        $this->add($category, "claim-{$claim->id}-loss", 'claim_loss', 'Fecha del siniestro', $claim->loss_date, false, $claim->loss_date->copy()->startOfDay(),
            description: $claim->claim_number ? "Siniestro N.º {$claim->claim_number}" : null);

        $this->add($category, "claim-{$claim->id}-created", 'claim_created', "Siniestro {$claim->code} registrado", $claim->created_at, true, $claim->created_at,
            description: $claim->insurer?->client?->display_name, userId: $claim->created_by);

        if ($claim->inspection_scheduled_at) {
            $this->add($category, "claim-{$claim->id}-inspection-scheduled", 'claim_inspection_scheduled', 'Inspección programada', $claim->inspection_scheduled_at, true, $claim->inspection_scheduled_at);
        }

        if ($claim->inspected_at) {
            $this->add($category, "claim-{$claim->id}-inspected", 'claim_inspected', 'Inspección realizada', $claim->inspected_at, true, $claim->inspected_at);
        }

        // Regla 3: cada entrega de la recepción mientras el siniestro estaba vigente lo cerró; su anulación lo reabrió.
        $deliveries = VehicleDelivery::where('reception_id', $claim->reception_id)
            ->where('delivered_at', '>=', $claim->created_at)
            ->when($claim->cancelled_at, fn ($q) => $q->where('delivered_at', '<=', $claim->cancelled_at))
            ->orderBy('id')
            ->get();
        $deliveryLink = $this->viewer->can('vehicle-deliveries.show');

        foreach ($deliveries as $delivery) {
            $link = $deliveryLink ? ['kind' => 'delivery', 'id' => $delivery->id] : null;
            $this->add($category, "delivery-{$delivery->id}-delivered", 'claim_closed', 'Siniestro cerrado', $delivery->delivered_at, true, $delivery->delivered_at,
                description: "Entrega {$delivery->delivery_number} del vehículo", userId: $delivery->delivered_by, automatic: true, voided: $delivery->cancelled_at ? 'Entrega anulada' : null, link: $link);

            if ($delivery->cancelled_at) {
                $this->add($category, "delivery-{$delivery->id}-cancelled", 'claim_reopened', 'Siniestro reabierto', $delivery->cancelled_at, true, $delivery->cancelled_at,
                    description: "Entrega {$delivery->delivery_number} anulada", reason: $this->reason($delivery->cancellation_reason, $delivery->cancellation_reason_code),
                    userId: $delivery->cancelled_by, automatic: true, link: $link);
            }
        }

        if ($claim->cancelled_at) {
            $this->add($category, "claim-{$claim->id}-cancelled", 'claim_cancelled', 'Siniestro cancelado', $claim->cancelled_at, true, $claim->cancelled_at,
                reason: $this->reason($claim->cancellation_reason, $claim->cancellation_reason_code), userId: $claim->cancelled_by);
        }
    }

    private function stageEvents(Claim $claim): void
    {
        $category = ClaimTimelineCategory::STAGE;

        $stages = ClaimStageEvent::where('claim_id', $claim->id)->orderBy('id')->get();
        $assignees = $this->userNames($stages->pluck('assigned_to'));

        foreach ($stages as $stage) {
            $details = array_filter([
                $stage->assigned_to ? 'Responsable: '.($assignees[$stage->assigned_to] ?? '—') : null,
                $stage->waiting_on ? 'Espera: '.$stage->waiting_on->label() : null,
                $stage->next_follow_up_date ? 'Próximo seguimiento: '.$stage->next_follow_up_date->format('d/m/Y') : null,
            ]);

            $this->add($category, "stage-{$stage->id}-started", 'stage_started', "Etapa iniciada: {$stage->stage->label()}", $stage->started_at, true, $stage->started_at,
                description: $details ? implode(' · ', $details) : null, userId: $stage->started_by);

            if ($stage->ended_at) {
                $this->add($category, "stage-{$stage->id}-ended", 'stage_ended', "Etapa cerrada: {$stage->stage->label()}", $stage->ended_at, true, $stage->ended_at,
                    description: $stage->end_reason?->label(), userId: $stage->ended_by, automatic: $stage->ended_by === null);
            }
        }
    }

    private function budgetEvents(Claim $claim): void
    {
        $category = ClaimTimelineCategory::BUDGET;
        $canLink = $this->viewer->can('budgets.show');

        $budgets = Budget::where('reception_id', $claim->reception_id)
            ->where('status', '!=', BudgetStatus::CANCELLED)
            ->with('parent')
            ->orderBy('id')
            ->get();

        foreach ($budgets as $budget) {
            $link = $canLink ? ['kind' => 'budget', 'id' => $budget->id] : null;
            $kind = $budget->parent ? "Complementario de {$budget->parent->code}" : $budget->kind->label();

            $this->add($category, "budget-{$budget->id}-created", 'budget_created', "Presupuesto {$budget->code} creado", $budget->created_at, true, $budget->created_at,
                description: $kind, userId: $budget->created_by, link: $link);

            if ($budget->insurer_sent_at) {
                $this->add($category, "budget-{$budget->id}-sent", 'budget_sent_to_insurer', "Presupuesto {$budget->code} enviado a la aseguradora", $budget->insurer_sent_at, false, $budget->updated_at,
                    description: $budget->insurer_sent_channel?->label(), userId: $budget->insurer_sent_by, link: $link);
            }

            if ($budget->approved_at) {
                $this->add($category, "budget-{$budget->id}-approved", 'budget_approved', "Presupuesto {$budget->code} aprobado", $budget->approved_at, true, $budget->approved_at,
                    amount: Decimal::of($budget->subtotal, 2), includesTax: false, link: $link);
            }
        }
    }

    private function authorizationEvents(Claim $claim): void
    {
        $category = ClaimTimelineCategory::AUTHORIZATION;
        $canLink = $this->viewer->can('budgets.show');

        $authorizations = InsurerAuthorization::where('claim_id', $claim->id)->with(['budget', 'items'])->orderBy('id')->get();

        foreach ($authorizations as $authorization) {
            $budget = $authorization->budget;
            $link = $canLink ? ['kind' => 'budget', 'id' => $authorization->budget_id] : null;
            $rejected = $authorization->items
                ->filter(fn ($item) => $item->decision !== InsurerAuthorizationDecision::AUTHORIZED)
                ->map(fn ($item) => $item->description.' ('.$item->decision->label().($item->rejection_reason ? ': '.$item->rejection_reason->label() : '').')');

            $description = implode(' · ', array_filter([
                "Versión {$authorization->version}",
                $authorization->result->label(),
                $authorization->authorization_number ? "N.º {$authorization->authorization_number}" : null,
                $authorization->valid_until ? 'Vigente hasta '.$authorization->valid_until->format('d/m/Y') : null,
                $rejected->isNotEmpty() ? 'No cubierto o recortado: '.$rejected->implode(', ') : null,
            ]));

            $this->add($category, "authorization-{$authorization->id}-decided", 'authorization_registered', "Autorización del presupuesto {$budget->code}", $authorization->decided_at, false, $authorization->created_at,
                description: $description, userId: $authorization->registered_by, amount: Decimal::of($authorization->authorized_total, 2), includesTax: false,
                voided: $authorization->invalidated_at ? 'Invalidada' : ($authorization->superseded_at ? 'Sustituida' : null), link: $link);

            if ($authorization->superseded_at) {
                $this->add($category, "authorization-{$authorization->id}-superseded", 'authorization_superseded', "Autorización del presupuesto {$budget->code} sustituida",
                    $authorization->superseded_at, true, $authorization->superseded_at, description: "Versión {$authorization->version}", link: $link);
            }

            if ($authorization->invalidated_at) {
                $this->add($category, "authorization-{$authorization->id}-invalidated", 'authorization_invalidated', "Autorización del presupuesto {$budget->code} invalidada",
                    $authorization->invalidated_at, true, $authorization->invalidated_at, description: "Versión {$authorization->version}", reason: $authorization->invalidation_reason, link: $link);
            }
        }
    }

    private function documentEvents(Claim $claim): void
    {
        $category = ClaimTimelineCategory::DOCUMENT;

        foreach (ClaimDocument::withTrashed()->where('claim_id', $claim->id)->orderBy('id')->get() as $document) {
            $this->add($category, "document-{$document->id}-uploaded", 'document_uploaded', "Documento subido: {$document->type->label()}", $document->created_at, true, $document->created_at,
                description: $document->original_name, userId: $document->uploaded_by, voided: $document->deleted_at ? 'Dado de baja' : null);

            if ($document->deleted_at) {
                $this->add($category, "document-{$document->id}-deleted", 'document_deleted', "Documento dado de baja: {$document->type->label()}", $document->deleted_at, true, $document->deleted_at,
                    description: $document->original_name, reason: $document->deletion_reason, userId: $document->deleted_by);
            }
        }
    }

    private function requirementEvents(Claim $claim): void
    {
        $category = ClaimTimelineCategory::REQUIREMENT;

        foreach (ClaimRequirementCheck::where('claim_id', $claim->id)->with('requirement')->orderBy('id')->get() as $check) {
            $this->add($category, "requirement-check-{$check->id}", 'requirement_checked', "Requisito {$check->status->label()}: {$check->requirement->name}", $check->checked_at, true, $check->checked_at,
                description: $check->notes, userId: $check->checked_by);
        }
    }

    private function workOrderEvents(Collection $workOrders): void
    {
        $category = ClaimTimelineCategory::WORK_ORDER;

        foreach ($workOrders as $workOrder) {
            $link = ['kind' => 'work_order', 'id' => $workOrder->id];

            if ($workOrder->started_at) {
                $this->add($category, "work-order-{$workOrder->id}-started", 'work_order_started', "Orden de trabajo {$workOrder->code} iniciada", $workOrder->started_at, true, $workOrder->started_at, link: $link);
            }

            if ($workOrder->completed_at) {
                $this->add($category, "work-order-{$workOrder->id}-completed", 'work_order_completed', "Orden de trabajo {$workOrder->code} completada", $workOrder->completed_at, true, $workOrder->completed_at, link: $link);
            }
        }
    }

    private function allocationEvents(Claim $claim): void
    {
        $category = ClaimTimelineCategory::ALLOCATION;
        $canLink = $this->viewer->can('work-orders.show');

        $allocations = WorkOrderAllocation::where('claim_id', $claim->id)
            ->whereNotNull('confirmed_at')
            ->with(['workOrder', 'lines'])
            ->orderBy('id')
            ->get();

        foreach ($allocations as $allocation) {
            $code = $allocation->workOrder?->code;
            $link = $canLink ? ['kind' => 'work_order', 'id' => $allocation->work_order_id] : null;
            $portion = fn (callable $filter) => $allocation->lines->filter(fn ($line) => $filter($line->portion_type))
                ->reduce(fn (string $sum, $line) => bcadd($sum, (string) $line->amount, 2), '0.00');

            $description = implode(' · ', [
                "Versión {$allocation->version}",
                'Aseguradora '.Format::money($portion(fn ($type) => $type === AllocationPortionType::INSURER_COVERED)),
                'Dueño '.Format::money($portion(fn ($type) => $type->isOwner())),
                'Taller '.Format::money($portion(fn ($type) => $type === AllocationPortionType::WORKSHOP_ABSORBED)),
            ]);

            $this->add($category, "allocation-{$allocation->id}-confirmed", 'allocation_confirmed', "Reparto de {$code} confirmado", $allocation->confirmed_at, true, $allocation->confirmed_at,
                description: $description, userId: $allocation->confirmed_by, amount: Decimal::of($allocation->sale_total, 2), includesTax: false,
                voided: $allocation->superseded_at ? 'Sustituido' : null, link: $link);

            if ($allocation->superseded_at) {
                $this->add($category, "allocation-{$allocation->id}-superseded", 'allocation_superseded', "Reparto de {$code} sustituido", $allocation->superseded_at, true, $allocation->superseded_at,
                    description: "Versión {$allocation->version}", link: $link);
            }
        }
    }

    /**
     * Facturas emitidas de las OT del siniestro (también las anuladas), con sus notas de crédito y retenciones
     * (categoría `invoice`) y sus pagos (categoría `payment`).
     */
    private function billingEvents(Claim $claim, Collection $workOrders, bool $invoices, bool $payments): void
    {
        $insurerClientId = $claim->insurer?->client_id;

        $rows = Invoice::whereIn('work_order_id', $workOrders->pluck('id'))
            ->whereNotNull('issued_at')
            ->with(['workOrder', ...($invoices ? ['creditNotes', 'withholdings'] : []), ...($payments ? ['payments'] : [])])
            ->orderBy('id')
            ->get();

        // Los pagos no tienen pantalla propia: su enlace es la factura.
        $canLink = $this->viewer->can('invoices.show');

        foreach ($rows as $invoice) {
            $link = $canLink ? ['kind' => 'invoice', 'id' => $invoice->id] : null;
            $recipient = $invoice->client_id === $insurerClientId ? 'A la aseguradora' : 'Al cliente';

            if ($invoices) {
                $category = ClaimTimelineCategory::INVOICE;

                $this->add($category, "invoice-{$invoice->id}-issued", 'invoice_issued', "Factura {$invoice->number} emitida", $invoice->issued_at, true, $invoice->issued_at,
                    description: implode(' · ', array_filter([$recipient, $invoice->customer_name, $invoice->workOrder?->code, $invoice->condition->label()])),
                    userId: $invoice->issued_by, amount: Decimal::of($invoice->total, 2), includesTax: true, voided: $invoice->cancelled_at ? 'Anulada' : null, link: $link);

                if ($invoice->cancelled_at) {
                    $this->add($category, "invoice-{$invoice->id}-cancelled", 'invoice_cancelled', "Factura {$invoice->number} anulada", $invoice->cancelled_at, true, $invoice->cancelled_at,
                        reason: $this->reason($invoice->cancellation_reason, $invoice->cancellation_reason_code), userId: $invoice->cancelled_by, link: $link);
                }

                foreach ($invoice->creditNotes as $note) {
                    $this->add($category, "credit-note-{$note->id}-registered", 'credit_note_registered', "Nota de crédito {$note->number} de la factura {$invoice->number}", $note->issue_date, false, $note->created_at,
                        description: $note->reason_code?->label(), userId: $note->registered_by, amount: Decimal::of($note->total, 2), includesTax: true,
                        voided: $note->cancelled_at ? 'Anulada' : null, link: $link);

                    if ($note->cancelled_at) {
                        $this->add($category, "credit-note-{$note->id}-cancelled", 'credit_note_cancelled', "Nota de crédito {$note->number} anulada", $note->cancelled_at, true, $note->cancelled_at,
                            reason: $this->reason($note->cancellation_reason, $note->cancellation_reason_code), userId: $note->cancelled_by, link: $link);
                    }
                }

                // Una retención es impuesto retenido: su importe no lleva el rótulo del IVA.
                foreach ($invoice->withholdings as $withholding) {
                    $this->add($category, "withholding-{$withholding->id}-registered", 'withholding_registered', "Retención de {$withholding->tax->label()} de la factura {$invoice->number}", $withholding->withholding_date, false, $withholding->created_at,
                        description: $withholding->certificate_number ? "Comprobante {$withholding->certificate_number}" : null, userId: $withholding->registered_by,
                        amount: Decimal::of($withholding->amount, 2), voided: $withholding->cancelled_at ? 'Anulada' : null, link: $link);

                    if ($withholding->cancelled_at) {
                        $this->add($category, "withholding-{$withholding->id}-cancelled", 'withholding_cancelled', "Retención de {$withholding->tax->label()} anulada", $withholding->cancelled_at, true, $withholding->cancelled_at,
                            reason: $this->reason($withholding->cancellation_reason, $withholding->cancellation_reason_code), userId: $withholding->cancelled_by, link: $link);
                    }
                }
            }

            if ($payments) {
                $category = ClaimTimelineCategory::PAYMENT;

                foreach ($invoice->payments as $payment) {
                    $this->add($category, "payment-{$payment->id}-registered", 'payment_registered', "Pago de la factura {$invoice->number}", $payment->payment_date, false, $payment->created_at,
                        description: implode(' · ', array_filter([$payment->method->label(), $payment->receipt_number ? "Recibo {$payment->receipt_number}" : null])),
                        userId: $payment->created_by, amount: Decimal::of($payment->amount, 2), includesTax: true, voided: $payment->cancelled_at ? 'Anulado' : null, link: $link);

                    if ($payment->cancelled_at) {
                        $this->add($category, "payment-{$payment->id}-cancelled", 'payment_cancelled', "Pago de la factura {$invoice->number} anulado", $payment->cancelled_at, true, $payment->cancelled_at,
                            reason: $this->reason($payment->cancellation_reason, $payment->cancellation_reason_code), userId: $payment->cancelled_by, link: $link);
                    }
                }
            }
        }
    }

    /**
     * @param  CarbonInterface  $date  fecha del hecho; con `$hasTime` en false solo cuenta el día
     * @param  CarbonInterface  $recordedAt  cuándo se registró el dato: desempata dentro del día (regla 4)
     * @param  array{kind: string, id: int}|null  $link
     */
    private function add(
        ClaimTimelineCategory $category,
        string $key,
        string $type,
        string $title,
        CarbonInterface $date,
        bool $hasTime,
        CarbonInterface $recordedAt,
        ?string $description = null,
        ?string $reason = null,
        ?int $userId = null,
        bool $automatic = false,
        ?string $amount = null,
        ?bool $includesTax = null,
        ?string $voided = null,
        ?array $link = null,
    ): void {
        $this->events[] = [
            'key' => $key,
            'category' => ['value' => $category->value, 'label' => $category->label()],
            'type' => $type,
            'title' => $title,
            'description' => $description === '' ? null : $description,
            'reason' => $reason,
            'occurred_on' => $date->toDateString(),
            'occurred_at' => $hasTime ? $date : null,
            'user_id' => $userId,
            'automatic' => $automatic,
            'amount' => $amount,
            'amount_includes_tax' => $amount === null ? null : $includesTax,
            'voided' => $voided !== null,
            'voided_label' => $voided,
            'link' => $link,
            '_sort' => ($hasTime ? $date : $recordedAt)->format('Y-m-d H:i:s.u'),
            '_seq' => count($this->events),
        ];
    }

    /**
     * Del más reciente al más antiguo (P-5, regla 4), con los nombres de los responsables en una sola consulta.
     */
    private function sorted(): array
    {
        $names = $this->userNames(collect($this->events)->pluck('user_id'));

        return collect($this->events)
            ->sort(fn (array $a, array $b) => [$b['occurred_on'], $b['_sort'], $b['_seq']] <=> [$a['occurred_on'], $a['_sort'], $a['_seq']])
            ->map(function (array $event) use ($names) {
                $event['user_name'] = $event['user_id'] ? ($names[$event['user_id']] ?? null) : null;
                unset($event['user_id'], $event['_sort'], $event['_seq']);

                return $event;
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function userNames(Collection $ids): array
    {
        $ids = $ids->filter()->unique()->values();

        return $ids->isEmpty() ? [] : User::withTrashed()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /** Como `cancellationReasonText` del frontend: «Duplicado · texto», o solo el texto. */
    private function reason(?string $text, ?BackedEnum $code): ?string
    {
        $label = $code && method_exists($code, 'label') ? $code->label() : null;

        return implode(' · ', array_filter([$label, $text])) ?: null;
    }
}
