<?php

namespace App\Services;

use App\Enums\BudgetItemResponsibility;
use App\Enums\BudgetStatus;
use App\Enums\ClaimStage;
use App\Enums\ClaimStageEndReason;
use App\Enums\ClaimStatus;
use App\Enums\InsurerAuthorizationStatus;
use App\Enums\WorkOrderStatus;
use App\Exceptions\ClaimException;
use App\Models\Budget;
use App\Models\Claim;
use App\Models\ClaimDocument;
use App\Models\ClaimStageEvent;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Etapas operativas del siniestro (SIN-02, docs/diseno-sin-02.md, reglas 1 a 13). Se registran a mano, una abierta por
 * siniestro; la etapa sugerida solo señala la diferencia. Nada de esto cambia `claims.status`.
 */
class ClaimStageService
{
    /**
     * Registra una etapa nueva y cierra la abierta con el inicio de la nueva (regla 2).
     */
    public function start(Claim $claim, array $data, User $user): ClaimStageEvent
    {
        return DB::transaction(function () use ($claim, $data, $user) {
            $claim = $this->lockOpenClaim($claim);
            $open = $claim->openStage()->lockForUpdate()->first();

            $startedAt = isset($data['started_at']) ? Carbon::parse($data['started_at']) : now();
            $this->ensureValidStart($claim, $open, $startedAt);
            $documentIds = $this->validDocumentIds($claim, $data['document_ids'] ?? []);

            $open?->update([
                'ended_at' => $startedAt,
                'end_reason' => ClaimStageEndReason::NEXT_STAGE,
                'ended_by' => $user->id,
            ]);

            $event = ClaimStageEvent::create([
                'claim_id' => $claim->id,
                'stage' => $data['stage'],
                'started_at' => $startedAt,
                'assigned_to' => $data['assigned_to'] ?? $user->id,
                'waiting_on' => $data['waiting_on'] ?? null,
                'next_follow_up_date' => $data['next_follow_up_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'started_by' => $user->id,
            ]);

            $event->documents()->sync($documentIds);

            return $this->load($event);
        });
    }

    /**
     * Edita la etapa abierta: solo los campos de la regla 6.
     */
    public function update(ClaimStageEvent $event, array $data): ClaimStageEvent
    {
        return DB::transaction(function () use ($event, $data) {
            $claim = $this->lockOpenClaim($event->claim);
            $event = $this->lockOpenEvent($event);

            if ($event->stage === ClaimStage::OTHER && array_key_exists('notes', $data) && blank($data['notes'])) {
                throw ValidationException::withMessages(['notes' => 'Las notas son obligatorias en la etapa "Otra".']);
            }

            $event->update(collect($data)->only(['assigned_to', 'waiting_on', 'next_follow_up_date', 'notes'])->all());

            if (array_key_exists('document_ids', $data)) {
                $event->documents()->sync($this->validDocumentIds($claim, $data['document_ids'] ?? []));
            }

            return $this->load($event);
        });
    }

    /**
     * Cierra la etapa abierta sin abrir otra (regla 2, `manual`).
     */
    public function close(ClaimStageEvent $event, User $user): ClaimStageEvent
    {
        return DB::transaction(function () use ($event, $user) {
            $this->lockOpenClaim($event->claim);
            $event = $this->lockOpenEvent($event);

            $event->update(['ended_at' => now(), 'end_reason' => ClaimStageEndReason::MANUAL, 'ended_by' => $user->id]);

            return $this->load($event);
        });
    }

    public function load(ClaimStageEvent $event): ClaimStageEvent
    {
        return $event->load(['assignee', 'starter', 'ender', 'documents']);
    }

    /**
     * Etapa sugerida (regla 10): la primera regla que se cumple; null si el siniestro no está abierto.
     */
    public function suggested(Claim $claim): ?ClaimStage
    {
        if ($claim->status !== ClaimStatus::OPEN) {
            return null;
        }

        $budgets = Budget::where('reception_id', $claim->reception_id)
            ->whereIn('status', [BudgetStatus::SENT, BudgetStatus::APPROVED])
            ->with('workOrder')
            ->withExists([
                'items as has_insurer_items' => fn ($q) => $q->where('responsibility', BudgetItemResponsibility::INSURER),
                'insurerAuthorizations as has_current_authorization' => fn ($q) => $q->where('status', InsurerAuthorizationStatus::CURRENT),
            ])
            ->get();

        if ($budgets->contains(fn (Budget $b) => $b->has_insurer_items && ! $b->has_current_authorization)) {
            return ClaimStage::INSURER_AUTHORIZATION;
        }

        if ($budgets->contains(fn (Budget $b) => $b->status === BudgetStatus::SENT)) {
            return ClaimStage::OWNER_ACCEPTANCE;
        }

        $workOrders = $budgets->pluck('workOrder')->filter()
            ->reject(fn ($wo) => $wo->status === WorkOrderStatus::CANCELLED);

        $repairing = $budgets->contains(fn (Budget $b) => $b->workOrder === null)
            || $workOrders->contains(fn ($wo) => in_array($wo->status, [WorkOrderStatus::PENDING, WorkOrderStatus::IN_PROGRESS, WorkOrderStatus::PAUSED], true));

        if ($budgets->isNotEmpty() && $repairing) {
            return ClaimStage::REPAIR;
        }

        if ($workOrders->isNotEmpty()) {
            return ClaimStage::BILLING;
        }

        return $claim->inspected_at === null ? ClaimStage::INSPECTION : ClaimStage::QUOTE;
    }

    /**
     * Marcadores de la etapa abierta (reglas 11 y 12) para la ficha y el tablero.
     *
     * @return array{suggested_stage: ?ClaimStage, stage_mismatch: bool, follow_up_overdue: bool}
     */
    public function markers(Claim $claim, ?ClaimStageEvent $open): array
    {
        $suggested = $this->suggested($claim);

        return [
            'suggested_stage' => $suggested,
            'stage_mismatch' => $suggested !== null && $open?->stage !== $suggested,
            'follow_up_overdue' => (bool) $open?->followUpOverdue(),
        ];
    }

    /**
     * Tablero (regla 13): siniestros abiertos con su etapa abierta y los marcadores. "Sin etapa" primero; dentro de cada
     * etapa, los seguimientos atrasados primero y después por próximo seguimiento.
     *
     * @param  array{assigned_to?: int|null, insurer_id?: int|null, overdue?: bool|null}  $filters
     */
    public function board(array $filters): Collection
    {
        $today = today()->toDateString();

        $claims = Claim::query()
            ->where('status', ClaimStatus::OPEN)
            ->with(['insurer.client', 'reception.vehicle', 'openStage.assignee'])
            ->when($filters['insurer_id'] ?? null, fn ($q, $id) => $q->where('insurer_id', $id))
            ->when($filters['assigned_to'] ?? null, fn ($q, $id) => $q->whereHas('openStage', fn ($s) => $s->where('assigned_to', $id)))
            ->when($filters['overdue'] ?? false, fn ($q) => $q->whereHas('openStage', fn ($s) => $s->whereDate('next_follow_up_date', '<', $today)))
            ->orderBy('id')
            ->get();

        $order = array_flip(array_map(fn (ClaimStage $s) => $s->value, ClaimStage::cases()));

        return $claims
            ->map(fn (Claim $claim) => ['claim' => $claim, 'stage' => $claim->openStage, ...$this->markers($claim, $claim->openStage)])
            ->sortBy(fn (array $row) => [
                $row['stage'] === null ? -1 : $order[$row['stage']->stage->value],
                $row['follow_up_overdue'] ? 0 : 1,
                $row['stage']?->next_follow_up_date?->toDateString() ?? '9999-12-31',
                $row['claim']->id,
            ])
            ->values();
    }

    private function lockOpenClaim(Claim $claim): Claim
    {
        $claim = Claim::whereKey($claim->id)->lockForUpdate()->firstOrFail();

        if ($claim->status !== ClaimStatus::OPEN) {
            throw new ClaimException(
                'El siniestro no está abierto: sus etapas no se registran ni se modifican.',
                422,
                'CLAIM_STAGE_CLAIM_NOT_OPEN'
            );
        }

        return $claim;
    }

    private function lockOpenEvent(ClaimStageEvent $event): ClaimStageEvent
    {
        $event = ClaimStageEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();

        if (! $event->isOpen()) {
            throw new ClaimException('La etapa está cerrada: no se modifica.', 422, 'CLAIM_STAGE_CLOSED');
        }

        return $event;
    }

    /**
     * Inicio (regla 3): no futuro, ni anterior al alta del siniestro ni al inicio de la etapa abierta.
     */
    private function ensureValidStart(Claim $claim, ?ClaimStageEvent $open, Carbon $startedAt): void
    {
        $message = match (true) {
            $startedAt->greaterThan(now()) => 'El inicio de la etapa no puede ser futuro.',
            $startedAt->lessThan($claim->created_at) => 'El inicio de la etapa no puede ser anterior al alta del siniestro.',
            $open !== null && $startedAt->lessThan($open->started_at) => 'El inicio no puede ser anterior al de la etapa abierta ('.$open->started_at->format('d/m/Y H:i').').',
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['started_at' => $message]);
        }
    }

    /**
     * Documentos de la etapa (P-6): del mismo siniestro y no dados de baja.
     *
     * @param  int[]  $ids
     * @return int[]
     */
    private function validDocumentIds(Claim $claim, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return [];
        }

        $valid = ClaimDocument::where('claim_id', $claim->id)->whereIn('id', $ids)->pluck('id')->all();

        if (count($valid) !== count($ids)) {
            throw ValidationException::withMessages(['document_ids' => 'Los documentos deben ser del siniestro y no estar dados de baja.']);
        }

        return $ids;
    }
}
