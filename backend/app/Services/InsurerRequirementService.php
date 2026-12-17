<?php

namespace App\Services;

use App\Enums\ClaimRequirementStatus;
use App\Enums\ClaimStage;
use App\Enums\ClaimStatus;
use App\Exceptions\ClaimException;
use App\Exceptions\InsurerException;
use App\Models\Claim;
use App\Models\ClaimDocument;
use App\Models\ClaimRequirementCheck;
use App\Models\Insurer;
use App\Models\InsurerRequirement;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Requisitos de las aseguradoras y su lista de control en el siniestro (SIN-03, docs/diseno-sin-03.md, reglas 12 a 17).
 * Solo informativos: ninguna operación los controla (D-11). Orden de bloqueo: aseguradora o siniestro → requisito.
 */
class InsurerRequirementService
{
    /**
     * @return Collection<int, InsurerRequirement>
     */
    public function list(Insurer $insurer): Collection
    {
        return $insurer->requirements()->withCount('checks')->get();
    }

    public function create(Insurer $insurer, array $data): InsurerRequirement
    {
        return DB::transaction(function () use ($insurer, $data) {
            Insurer::whereKey($insurer->id)->lockForUpdate()->first();
            $this->ensureUniqueName($insurer, $data['name']);

            $requirement = $insurer->requirements()->create([
                ...$data,
                'sort_order' => $data['sort_order'] ?? ((int) $insurer->requirements()->max('sort_order') + 1),
            ]);

            return $requirement->loadCount('checks');
        });
    }

    public function update(InsurerRequirement $requirement, array $data): InsurerRequirement
    {
        return DB::transaction(function () use ($requirement, $data) {
            Insurer::whereKey($requirement->insurer_id)->lockForUpdate()->first();

            if (array_key_exists('name', $data)) {
                $this->ensureUniqueName($requirement->insurer, $data['name'], $requirement->id);
            }

            $requirement->update($data);

            return $requirement->loadCount('checks');
        });
    }

    /**
     * Regla 13: con marcas en algún siniestro no se elimina; se desactiva.
     */
    public function delete(InsurerRequirement $requirement): void
    {
        DB::transaction(function () use ($requirement) {
            $requirement = InsurerRequirement::whereKey($requirement->id)->lockForUpdate()->firstOrFail();

            if ($requirement->checks()->exists()) {
                throw new InsurerException(
                    'El requisito ya se marcó en algún siniestro y no puede eliminarse. Desactívelo para que no aparezca en los siniestros nuevos.',
                    409,
                    'INSURER_REQUIREMENT_IN_USE'
                );
            }

            $requirement->delete();
        });
    }

    /**
     * Lista de control del siniestro (reglas 14 y 17): los requisitos activos de su aseguradora más los inactivos ya
     * marcados. Los de la etapa abierta primero; después por etapa (sin etapa al final) y por orden.
     *
     * @return array{rows: Collection<int, array<string, mixed>>, pending_count: int}
     */
    public function checklist(Claim $claim): array
    {
        $checks = $claim->requirementChecks()->with(['checker', 'document'])->get()->keyBy('insurer_requirement_id');
        $openStage = $claim->openStage()->first()?->stage?->value;
        $stageOrder = array_flip(array_map(fn (ClaimStage $stage) => $stage->value, ClaimStage::cases()));

        $rows = InsurerRequirement::where('insurer_id', $claim->insurer_id)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $checks->keys()))
            ->get()
            ->map(fn (InsurerRequirement $requirement) => ['requirement' => $requirement, 'check' => $checks->get($requirement->id)])
            ->sortBy(fn (array $row) => [
                $openStage !== null && $row['requirement']->stage?->value === $openStage ? 0 : 1,
                $row['requirement']->stage === null ? PHP_INT_MAX : $stageOrder[$row['requirement']->stage->value],
                $row['requirement']->sort_order,
                $row['requirement']->id,
            ])
            ->values();

        return ['rows' => $rows, 'pending_count' => $rows->whereNull('check')->count()];
    }

    /**
     * Cantidad de requisitos pendientes del siniestro (regla 17), para la alerta del resumen.
     */
    public function pendingCount(Claim $claim): int
    {
        return InsurerRequirement::where('insurer_id', $claim->insurer_id)
            ->where('is_active', true)
            ->whereDoesntHave('checks', fn ($q) => $q->where('claim_id', $claim->id))
            ->count();
    }

    /**
     * Marca un requisito (reglas 14 a 16): `pending` borra la marca. Con el siniestro abierto o cerrado; cancelado no.
     */
    public function mark(Claim $claim, InsurerRequirement $requirement, array $data, User $user): ?ClaimRequirementCheck
    {
        return DB::transaction(function () use ($claim, $requirement, $data, $user) {
            $claim = Claim::whereKey($claim->id)->lockForUpdate()->firstOrFail();

            if ($claim->status === ClaimStatus::CANCELLED) {
                throw new ClaimException(
                    'El siniestro está cancelado: sus requisitos no se marcan.',
                    422,
                    'CLAIM_REQUIREMENT_CLAIM_CANCELLED'
                );
            }

            $check = ClaimRequirementCheck::where('claim_id', $claim->id)
                ->where('insurer_requirement_id', $requirement->id)
                ->lockForUpdate()
                ->first();

            // Un requisito de otra aseguradora, o inactivo y sin marca en este siniestro, no está en su lista.
            abort_if($requirement->insurer_id !== $claim->insurer_id || (! $requirement->is_active && $check === null), 404);

            $status = ClaimRequirementStatus::from($data['status']);

            if ($status === ClaimRequirementStatus::PENDING) {
                $check?->delete();

                return null;
            }

            $values = [
                'status' => $status,
                'notes' => $data['notes'] ?? null,
                'claim_document_id' => $this->validDocumentId($claim, $data['claim_document_id'] ?? null),
                'checked_by' => $user->id,
                'checked_at' => now(),
            ];

            $check === null
                ? $check = ClaimRequirementCheck::create(['claim_id' => $claim->id, 'insurer_requirement_id' => $requirement->id, ...$values])
                : $check->update($values);

            return $check->load(['checker', 'document']);
        });
    }

    private function ensureUniqueName(Insurer $insurer, string $name, ?int $exceptId = null): void
    {
        $exists = InsurerRequirement::where('insurer_id', $insurer->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->when($exceptId, fn ($q, $id) => $q->whereKeyNot($id))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['name' => 'La aseguradora ya tiene un requisito con ese nombre.']);
        }
    }

    /**
     * Documento que respalda la marca (regla 14): del mismo siniestro y no dado de baja.
     */
    private function validDocumentId(Claim $claim, ?int $id): ?int
    {
        if ($id === null) {
            return null;
        }

        if (! ClaimDocument::where('claim_id', $claim->id)->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['claim_document_id' => 'El documento debe ser del siniestro y no estar dado de baja.']);
        }

        return $id;
    }
}
