<?php

namespace App\Services;

use App\Enums\BudgetItemResponsibility;
use App\Enums\BudgetItemType;
use App\Enums\BudgetKind;
use App\Enums\BudgetStatus;
use App\Enums\ClaimStatus;
use App\Enums\ClientAcceptanceKind;
use App\Enums\ClientNotificationType;
use App\Enums\DiagnosticStatus;
use App\Enums\DocumentSeries;
use App\Enums\WorkOrderStatus;
use App\Exceptions\BudgetException;
use App\Exceptions\PartException;
use App\Exceptions\ServiceException;
use App\Models\Budget;
use App\Models\BudgetClientAcceptance;
use App\Models\BudgetItem;
use App\Models\Claim;
use App\Models\Diagnostic;
use App\Models\DiagnosticItem;
use App\Models\Part;
use App\Models\Service;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BudgetService
{
    public function __construct(
        protected ReceptionStatusService $receptionStatusService,
        protected ClientNotificationService $clientNotificationService,
        protected InternalNotificationService $internalNotificationService,
        protected DocumentSequenceService $documentSequences,
        protected InsurerAuthorizationService $insurerAuthorizationService,
        protected OwnerShareService $ownerShare
    ) {}

    /** Mayor importe que entra en las columnas decimal(14,2) del presupuesto y sus ítems. */
    public const MAX_AMOUNT = '999999999999.99';

    /**
     * Total del ítem (cantidad × precio, sin IVA) con BCMath.
     */
    public function itemTotal(int|float|string $quantity, int|float|string $unitPrice): string
    {
        $total = Decimal::round(bcmul(Decimal::of($quantity, 2), Decimal::of($unitPrice, 2), 4), 2);

        $this->ensureAmountInRange($total);

        return $total;
    }

    public function recalculateBudget(Budget $budget): Budget
    {
        $subtotal = $budget->items()->pluck('total')
            ->reduce(fn (string $sum, $total) => bcadd($sum, Decimal::of($total, 2), 2), '0.00');

        // Misma tasa con la que nacen las líneas de la factura (porcentaje entero).
        $taxRate = (string) (int) config('invoice.default_tax_rate', 10);

        $tax = Decimal::round(bcdiv(bcmul($subtotal, $taxRate, 4), '100', 4), 2);

        $total = bcadd($subtotal, $tax, 2);

        // El total (con IVA) es el mayor de los tres importes.
        $this->ensureAmountInRange($total);

        $budget->update([
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total' => $total,
        ]);

        return $budget->refresh();
    }

    /**
     * Una línea a cargo de la aseguradora exige un siniestro abierto en la recepción del presupuesto (M5). Sin
     * enviarla, la línea queda (o sigue) a cargo del dueño.
     */
    public function ensureResponsibilityAllowed(Budget $budget, array $data): void
    {
        if (($data['responsibility'] ?? null) !== BudgetItemResponsibility::INSURER->value) {
            return;
        }

        $hasOpenClaim = Claim::where('reception_id', $budget->reception_id)
            ->where('status', ClaimStatus::OPEN)
            ->exists();

        if (! $hasOpenClaim) {
            throw new BudgetException(
                'Solo se puede cargar una línea a la aseguradora si la recepción tiene un siniestro abierto.',
                422,
                'BUDGET_ITEM_INSURER_WITHOUT_CLAIM'
            );
        }
    }

    /**
     * Un importe fuera de rango haría fallar el guardado (MySQL estricto): se
     * rechaza como error de negocio, nunca 500.
     */
    private function ensureAmountInRange(string $amount): void
    {
        if (bccomp($amount, self::MAX_AMOUNT, 2) > 0) {
            throw new BudgetException(
                'El importe supera el máximo permitido para un presupuesto (999.999.999.999,99).',
                422,
                'BUDGET_AMOUNT_OUT_OF_RANGE'
            );
        }
    }

    public function send(Budget $budget): Budget
    {
        if ($budget->status !== BudgetStatus::DRAFT) {
            throw new BudgetException(
                'Solo se pueden enviar presupuestos en estado borrador.',
                422,
                'BUDGET_NOT_SENDABLE'
            );
        }

        $this->receptionStatusService->ensureEditable($budget->reception_id);

        if (! $budget->items()->exists()) {
            throw new BudgetException(
                'No se puede enviar un presupuesto sin ítems.',
                422,
                'BUDGET_WITHOUT_ITEMS'
            );
        }

        // El borrador se arma libremente; al cliente se le envía con el diagnóstico cerrado.
        $openDiagnostics = Diagnostic::where('reception_id', $budget->reception_id)
            ->whereIn('status', [DiagnosticStatus::PENDING->value, DiagnosticStatus::IN_PROGRESS->value])
            ->orderBy('id')
            ->pluck('id');

        if ($openDiagnostics->isNotEmpty()) {
            throw new BudgetException(
                'La recepción tiene diagnósticos sin terminar ('.$openDiagnostics->map(fn ($id) => "#{$id}")->implode(', ')
                    .'): termínelos o cancélelos antes de enviar el presupuesto.',
                422,
                'BUDGET_DIAGNOSTICS_PENDING'
            );
        }

        return DB::transaction(function () use ($budget) {
            $budget->update([
                'status' => BudgetStatus::SENT,
            ]);

            // Aviso al cliente (cada envío, también tras reabrir).
            $this->clientNotificationService->notify(
                ClientNotificationType::BUDGET_SENT,
                $budget,
                $budget->reception?->client
            );

            return $budget->refresh();
        });
    }

    /**
     * @param  array{channel?: string|null, contact?: string|null, notes?: string|null}  $decision
     */
    public function approve(Budget $budget, User $user, array $decision = []): Budget
    {
        if ($budget->status !== BudgetStatus::SENT) {
            throw new BudgetException(
                'Solo se pueden aprobar presupuestos enviados.',
                422,
                'BUDGET_NOT_APPROVABLE'
            );
        }

        $this->receptionStatusService->ensureEditable($budget->reception_id);

        if (! $budget->items()->exists()) {
            throw new BudgetException(
                'No se puede aprobar un presupuesto sin items.',
                422,
                'BUDGET_WITHOUT_ITEMS'
            );
        }

        return DB::transaction(function () use ($budget, $user, $decision) {
            $this->recalculateBudget($budget);

            $budget->update([
                'status' => BudgetStatus::APPROVED,
                'approved_at' => now(),
            ]);

            $this->recordClientAcceptance($budget, ClientAcceptanceKind::APPROVAL, $user, $decision);

            $this->internalNotificationService->budgetDecided($budget);

            return $budget->refresh();
        });
    }

    /**
     * @param  array{channel?: string|null, contact?: string|null, notes?: string|null}  $decision
     */
    public function reject(Budget $budget, User $user, array $decision = []): Budget
    {
        if ($budget->status !== BudgetStatus::SENT) {
            throw new BudgetException(
                'Solo se pueden rechazar presupuestos enviados.',
                422,
                'BUDGET_NOT_REJECTABLE'
            );
        }

        $this->receptionStatusService->ensureEditable($budget->reception_id);

        return DB::transaction(function () use ($budget, $user, $decision) {
            $budget->update([
                'status' => BudgetStatus::REJECTED,
            ]);

            $this->recordClientAcceptance($budget, ClientAcceptanceKind::REJECTION, $user, $decision);

            $this->internalNotificationService->budgetDecided($budget);

            return $budget->refresh();
        });
    }

    /**
     * Re-aceptación del dueño (M7, decisión B): con el presupuesto aprobado y su OT no cancelada, confirma el importe
     * actual a su cargo (sin la OT, según el presupuesto; con la OT, según la ejecución, sin los extras). Con la OT
     * completada también: es la salida del Ejemplo 2 cuando el reparto supera lo aceptado (R5, M8). La recepción
     * cerrada la impide. No exige que el importe haya subido y no cambia el estado del presupuesto.
     *
     * @param  array{channel: string, contact?: string|null, notes?: string|null}  $decision
     */
    public function reaccept(Budget $budget, User $user, array $decision): BudgetClientAcceptance
    {
        if ($budget->status !== BudgetStatus::APPROVED) {
            throw new BudgetException(
                'Solo se registra una re-aceptación con el presupuesto aprobado.',
                422,
                'BUDGET_NOT_REACCEPTABLE'
            );
        }

        $this->receptionStatusService->ensureEditable($budget->reception_id);

        return DB::transaction(function () use ($budget, $user, $decision) {
            $budget = Budget::whereKey($budget->id)->lockForUpdate()->firstOrFail();
            $workOrder = $budget->workOrder()->first();

            if ($workOrder && $workOrder->status === WorkOrderStatus::CANCELLED) {
                throw new BudgetException(
                    'La orden de trabajo del presupuesto está cancelada: no admite una re-aceptación.',
                    422,
                    'BUDGET_NOT_REACCEPTABLE'
                );
            }

            $ownerAmount = $workOrder
                ? $this->ownerShare->workOrderOwnerAmount($workOrder)
                : $this->ownerShare->budgetOwnerAmount($budget);

            return $this->recordClientAcceptance($budget, ClientAcceptanceKind::RE_ACCEPTANCE, $user, $decision, $ownerAmount)
                ->load(['decidedBy', 'insurerAuthorization']);
        });
    }

    /**
     * Evidencia de la respuesta del cliente: quién la registró, cuándo, por qué medio y el importe sin IVA a su cargo
     * (en un particular, el subtotal; en un siniestro, su parte: OwnerShareService). En un siniestro abierto guarda
     * además la autorización vigente y el deducible (M7).
     */
    private function recordClientAcceptance(
        Budget $budget,
        ClientAcceptanceKind $kind,
        User $user,
        array $decision,
        ?string $ownerAmount = null
    ): BudgetClientAcceptance {
        $claim = $this->ownerShare->openClaim($budget->reception_id);

        return $budget->clientAcceptances()->create([
            'kind' => $kind,
            'decided_by' => $user->id,
            'decided_at' => now(),
            'channel' => $decision['channel'] ?? null,
            'contact' => $decision['contact'] ?? null,
            'notes' => $decision['notes'] ?? null,
            'owner_amount' => $ownerAmount ?? $this->ownerShare->budgetOwnerAmount($budget),
            'insurer_authorization_id' => $this->ownerShare->currentAuthorization($budget, $claim)?->id,
            'deductible_amount' => $claim?->deductible_amount,
        ]);
    }

    public function cancel(Budget $budget): Budget
    {
        if (! in_array($budget->status, [
            BudgetStatus::DRAFT,
            BudgetStatus::SENT,
        ], true)) {
            throw new BudgetException(
                'El presupuesto no puede ser cancelado en su estado actual.',
                422,
                'BUDGET_NOT_CANCELLABLE'
            );
        }

        return DB::transaction(function () use ($budget) {
            $budget->update([
                'status' => BudgetStatus::CANCELLED,
            ]);

            $this->insurerAuthorizationService->invalidateCurrent($budget, 'Presupuesto cancelado.');

            return $budget->refresh();
        });
    }

    public function reopen(Budget $budget): Budget
    {
        if ($budget->status !== BudgetStatus::REJECTED) {
            throw new BudgetException(
                'Solo se pueden reabrir presupuestos rechazados.',
                422,
                'BUDGET_NOT_REOPENABLE'
            );
        }

        $this->receptionStatusService->ensureEditable($budget->reception_id);

        return DB::transaction(function () use ($budget) {
            $budget->update([
                'status' => BudgetStatus::DRAFT,
                'approved_at' => null,
            ]);

            // El presupuesto puede cambiar: la autorización deja de valer y se registra de nuevo al reenviarlo (M6).
            $this->insurerAuthorizationService->invalidateCurrent($budget, 'Presupuesto reabierto.');

            return $budget->refresh();
        });
    }

    /**
     * Normaliza el vínculo con los catálogos de un ítem: solo los repuestos
     * llevan part_id y solo los servicios llevan service_id.
     */
    public function prepareCatalogItem(array $data, ?BudgetItem $item = null): array
    {
        $type = isset($data['type'])
            ? BudgetItemType::from($data['type'])
            : $item?->type;

        if ($type !== BudgetItemType::PART) {
            $data['part_id'] = null;
        }

        if ($type !== BudgetItemType::SERVICE) {
            $data['service_id'] = null;
        }

        // Los repuestos no llevan tiempo estimado.
        if ($type === BudgetItemType::PART) {
            $data['estimated_hours'] = null;
        }

        return match ($type) {
            BudgetItemType::PART => $this->preparePartItem($data, $item),
            BudgetItemType::SERVICE => $this->prepareServiceItem($data, $item),
            default => $data,
        };
    }

    /**
     * El servicio debe estar activo; sin precio informado se usa el
     * precio estándar del catálogo.
     */
    private function prepareServiceItem(array $data, ?BudgetItem $item): array
    {
        $serviceId = array_key_exists('service_id', $data) ? $data['service_id'] : $item?->service_id;

        if (! $serviceId) {
            return $data;
        }

        $service = Service::findOrFail($serviceId);

        if (! $service->isUsable()) {
            throw new ServiceException(
                'El servicio está inactivo y no puede presupuestarse.',
                422,
                'SERVICE_NOT_USABLE'
            );
        }

        $serviceChanged = $item === null || (int) $item->service_id !== (int) $serviceId;

        if (! isset($data['unit_price']) && $serviceChanged) {
            $data['unit_price'] = $service->standard_price;
        }

        // Tiempo estimado: el informado, o el del catálogo × cantidad cuando
        // cambia el servicio o la cantidad.
        $quantityChanged = isset($data['quantity'])
            && ($item === null || bccomp((string) $data['quantity'], (string) $item->quantity, 2) !== 0);

        if (
            ! array_key_exists('estimated_hours', $data) &&
            ($serviceChanged || $quantityChanged) &&
            $service->estimated_hours !== null
        ) {
            $quantity = (string) ($data['quantity'] ?? $item?->quantity);

            $data['estimated_hours'] = Decimal::round(bcmul($service->estimated_hours, $quantity, 8), 2);
        }

        return $data;
    }

    private function preparePartItem(array $data, ?BudgetItem $item): array
    {
        $partId = array_key_exists('part_id', $data) ? $data['part_id'] : $item?->part_id;

        if (! $partId) {
            return $data;
        }

        $part = Part::findOrFail($partId);

        if (! $part->isUsable()) {
            throw new PartException(
                'El repuesto está inactivo y no puede presupuestarse.',
                422,
                'PART_NOT_USABLE'
            );
        }

        $quantity = (string) ($data['quantity'] ?? $item?->quantity);

        if (! $part->unit->allowsFractions() && Decimal::hasFraction(Decimal::of($quantity, 3))) {
            throw new BudgetException(
                "El repuesto se mide en {$part->unit->label()} y no admite cantidades fraccionadas.",
                422,
                'INVENTORY_FRACTIONAL_QUANTITY_NOT_ALLOWED'
            );
        }

        return $data;
    }

    /**
     * Solo el borrador de una recepción abierta. (Cancelar se permite aun con la recepción cerrada.)
     */
    public function ensureEditable(Budget $budget): void
    {
        if ($budget->status !== BudgetStatus::DRAFT) {
            throw new BudgetException(
                'El presupuesto no puede modificarse en su estado actual.',
                422,
                'BUDGET_NOT_EDITABLE'
            );
        }

        $this->receptionStatusService->ensureEditable($budget->reception_id);
    }

    public function create(array $data, int $userId): Budget
    {
        return DB::transaction(function () use ($data, $userId) {

            $receptionId = (int) $data['reception_id'];
            $this->receptionStatusService->ensureOpen($receptionId);

            $parentId = $data['parent_budget_id'] ?? null;
            if ($parentId !== null) {
                $this->ensureValidParent($receptionId, (int) $parentId);
            }
            $diagnosticItemIds = $this->validDiagnosticItemIds($receptionId, $data['diagnostic_item_ids'] ?? []);

            $budget = $this->documentSequences->create(DocumentSeries::BUDGET, fn (string $code) => Budget::create([
                'reception_id' => $receptionId,
                'created_by' => $userId,
                'code' => $code,
                'status' => BudgetStatus::DRAFT,
                'kind' => $parentId !== null ? BudgetKind::SUPPLEMENT : BudgetKind::INITIAL,
                'parent_budget_id' => $parentId,
                'subtotal' => 0,
                'tax' => 0,
                'total' => 0,
                'notes' => $data['notes'] ?? null,
            ]));

            if ($diagnosticItemIds !== []) {
                $budget->diagnosticItems()->sync($diagnosticItemIds);
            }

            // Presupuestar pone la recepción "en proceso".
            $this->receptionStatusService->sync($budget->reception_id);

            return $budget;
        });
    }

    public function update(Budget $budget, array $data): Budget
    {
        $this->ensureEditable($budget);

        return DB::transaction(function () use ($budget, $data) {
            // SIN-01 (regla 5): el tipo sale del padre y solo cambia en borrador (ya lo exige ensureEditable).
            if (array_key_exists('parent_budget_id', $data)) {
                $parentId = $data['parent_budget_id'];
                if ($parentId !== null) {
                    $this->ensureValidParent($budget->reception_id, (int) $parentId, $budget);
                }
                $data['kind'] = $parentId !== null ? BudgetKind::SUPPLEMENT : BudgetKind::INITIAL;
            }

            if (array_key_exists('diagnostic_item_ids', $data)) {
                $budget->diagnosticItems()->sync($this->validDiagnosticItemIds($budget->reception_id, $data['diagnostic_item_ids'] ?? []));
                unset($data['diagnostic_item_ids']);
            }

            $budget->update($data);

            return $budget->refresh();
        });
    }

    /**
     * SIN-01 (regla 3): el padre es un presupuesto inicial aprobado de la misma recepción. Un solo nivel: un
     * complementario no tiene complementarios.
     */
    private function ensureValidParent(int $receptionId, int $parentId, ?Budget $budget = null): void
    {
        $parent = Budget::find($parentId);

        $reason = match (true) {
            $parent === null => 'el presupuesto inicial no existe.',
            $budget !== null && $parent->id === $budget->id => 'un presupuesto no puede ser complementario de sí mismo.',
            $parent->reception_id !== $receptionId => "{$parent->code} es de otra recepción.",
            $parent->kind === BudgetKind::SUPPLEMENT => "{$parent->code} ya es complementario: el nuevo debe colgar del presupuesto inicial.",
            $parent->status !== BudgetStatus::APPROVED => "{$parent->code} no está aprobado.",
            $budget !== null && $budget->supplements()->exists() => "{$budget->code} tiene complementarios y no puede ser complementario.",
            default => null,
        };

        if ($reason !== null) {
            throw new BudgetException(
                "No se puede vincular el presupuesto complementario: {$reason}",
                422,
                'BUDGET_PARENT_INVALID'
            );
        }
    }

    /**
     * SIN-01 (regla 13): ítems de diagnósticos no cancelados de la misma recepción.
     *
     * @param  array<int, int|string>|null  $ids
     * @return array<int, int>
     */
    private function validDiagnosticItemIds(int $receptionId, ?array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids ?? [])));
        if ($ids === []) {
            return [];
        }

        $valid = DiagnosticItem::whereIn('id', $ids)
            ->whereHas('diagnostic', fn ($query) => $query
                ->where('reception_id', $receptionId)
                ->where('status', '!=', DiagnosticStatus::CANCELLED->value))
            ->pluck('id')
            ->all();

        if (count($valid) !== count($ids)) {
            throw ValidationException::withMessages([
                'diagnostic_item_ids' => 'Los ítems de diagnóstico tienen que ser de diagnósticos no cancelados de la misma recepción.',
            ]);
        }

        return $ids;
    }

    /**
     * SIN-01 (reglas 7 a 11): fecha y medio del envío del presupuesto a la aseguradora. Se corrige hasta que se registra
     * la primera autorización; no bloquea nada.
     *
     * @param  array{sent_at: string, channel?: string|null}  $data
     */
    public function registerInsurerSend(Budget $budget, array $data, User $user): Budget
    {
        return DB::transaction(function () use ($budget, $data, $user) {
            $budget = Budget::whereKey($budget->id)->lockForUpdate()->firstOrFail();

            $notAllowed = fn (string $reason) => new BudgetException(
                "No se puede registrar el envío a la aseguradora: {$reason}",
                422,
                'BUDGET_INSURER_SEND_NOT_ALLOWED'
            );

            if (! in_array($budget->status, [BudgetStatus::SENT, BudgetStatus::APPROVED], true)) {
                throw $notAllowed('el presupuesto tiene que estar enviado o aprobado.');
            }

            $hasOpenClaim = Claim::where('reception_id', $budget->reception_id)
                ->where('status', ClaimStatus::OPEN)
                ->exists();
            if (! $hasOpenClaim) {
                throw $notAllowed('la recepción no tiene un siniestro abierto.');
            }

            if (! $budget->items()->where('responsibility', BudgetItemResponsibility::INSURER->value)->exists()) {
                throw $notAllowed('el presupuesto no tiene ítems a cargo de la aseguradora.');
            }

            $firstDecision = $budget->insurerAuthorizations()->min('decided_at');
            if ($budget->insurer_sent_at !== null && $firstDecision !== null) {
                throw $notAllowed('ya hay una autorización registrada y la fecha de envío no se corrige.');
            }

            $sentAt = (string) $data['sent_at'];
            if ($sentAt < $budget->created_at->toDateString()) {
                throw ValidationException::withMessages([
                    'sent_at' => 'La fecha de envío no puede ser anterior a la creación del presupuesto.',
                ]);
            }
            if ($firstDecision !== null && $sentAt > substr((string) $firstDecision, 0, 10)) {
                throw ValidationException::withMessages([
                    'sent_at' => 'La fecha de envío no puede ser posterior a la autorización ya registrada.',
                ]);
            }

            $budget->update([
                'insurer_sent_at' => $sentAt,
                'insurer_sent_channel' => $data['channel'] ?? null,
                'insurer_sent_by' => $user->id,
            ]);

            return $budget->refresh();
        });
    }

    public function delete(Budget $budget): void
    {
        $this->ensureEditable($budget);

        DB::transaction(function () use ($budget) {
            $budget->delete();

            $this->receptionStatusService->sync($budget->reception_id);
        });
    }
}
