<?php

namespace App\Services;

use App\Enums\ApprovalMode;
use App\Enums\CancellationReasonCode;
use App\Enums\OperationApprovalStatus;
use App\Enums\SensitiveOperation;
use App\Exceptions\OperationApprovalException;
use App\Models\OperationApproval;
use App\Models\OperationPolicy;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

/**
 * Política de autorización adicional de las operaciones sensibles (SEG-04, reglas de negocio 6.40). Decide si una
 * operación necesita la aprobación de otro usuario y, si la necesita, crea la solicitud en lugar de ejecutarla.
 * La ejecución de lo aprobado está en `OperationApprovalService`.
 */
class OperationPolicyService
{
    /**
     * Para activar `second_user` tiene que haber al menos este número de usuarios que puedan aprobar: hoy el
     * solicitante también es aprobador, y nadie aprueba su propia solicitud.
     */
    private const MIN_APPROVERS = 2;

    public function __construct(
        protected InternalNotificationService $notifications
    ) {}

    /**
     * Las 7 operaciones del catálogo con su política vigente.
     *
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        $policies = OperationPolicy::with('editor')->get()->keyBy(fn (OperationPolicy $policy) => $policy->operation->value);

        return array_map(
            fn (SensitiveOperation $operation) => $this->present($operation, $policies->get($operation->value)),
            SensitiveOperation::cases()
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function present(SensitiveOperation $operation, ?OperationPolicy $policy): array
    {
        $mode = $policy?->mode ?? ApprovalMode::NONE;

        return [
            'operation' => $operation->present(),
            'available' => $operation->available(),
            'mode' => ['value' => $mode->value, 'label' => $mode->label()],
            'min_amount' => $policy?->min_amount,
            'min_age_days' => $policy?->min_age_days,
            'approvers_count' => $operation->available() ? $this->approvers($operation)->count() : 0,
            'updated_at' => $policy?->updated_at,
            'updated_by' => $policy?->editor === null ? null : ['id' => $policy->editor->id, 'name' => "{$policy->editor->first_name} {$policy->editor->last_name}"],
        ];
    }

    /**
     * Cambia la política de una operación. Los campos que no llegan quedan como estaban (PATCH).
     *
     * @param  array{mode?: string, min_amount?: int|string|null, min_age_days?: int|null}  $data
     */
    public function update(SensitiveOperation $operation, array $data, User $user): OperationPolicy
    {
        if (! $operation->available()) {
            throw new OperationApprovalException(
                'Esta operación todavía no existe en el sistema: se podrá configurar con la Fase 2.',
                422,
                'OPERATION_NOT_AVAILABLE'
            );
        }

        return DB::transaction(function () use ($operation, $data, $user) {
            $policy = OperationPolicy::where('operation', $operation)->lockForUpdate()->first()
                ?? new OperationPolicy(['operation' => $operation, 'mode' => ApprovalMode::NONE]);

            $policy->fill(array_intersect_key($data, array_flip(['mode', 'min_amount', 'min_age_days'])));
            $policy->updated_by = $user->id;

            if ($policy->mode === ApprovalMode::SECOND_USER && $this->approvers($operation)->count() < self::MIN_APPROVERS) {
                throw new OperationApprovalException(
                    'Para pedir la aprobación de otro usuario tiene que haber al menos dos usuarios que puedan aprobar esta operación. Hoy solo el administrador aprueba: agregue otro administrador antes de activarla.',
                    422,
                    'OPERATION_POLICY_NO_APPROVER'
                );
            }

            $policy->save();

            return $policy->load('editor');
        });
    }

    /**
     * Usuarios (sin baja) que pueden aprobar la operación: el administrador, que tiene todos los permisos
     * (`Gate::before`), y quien tenga el permiso de aprobación por un rol o directo.
     *
     * @return Builder<User>
     */
    public function approvers(SensitiveOperation $operation): Builder
    {
        $permission = $operation->approvePermission();
        $exists = Permission::where('name', $permission)->where('guard_name', 'api')->exists();

        return User::query()->where(function (Builder $query) use ($permission, $exists) {
            $query->whereHas('roles', fn (Builder $roles) => $roles->where('name', 'administrador'));

            if ($exists) {
                $query->orWhere(fn (Builder $users) => $users->permission($permission));
            }
        });
    }

    /**
     * Se llama con el documento ya bloqueado y sus reglas ya comprobadas, justo antes de ejecutar la operación.
     * Devuelve la solicitud creada si la operación queda pendiente, o `null` si se ejecuta ahora. `$cashSessionId` es
     * la sesión de caja elegida para la contrapartida de la anulación de un cobro (COB-03, regla 14), o `null`.
     */
    public function requestIfRequired(
        SensitiveOperation $operation,
        Model $document,
        string $reason,
        ?CancellationReasonCode $reasonCode,
        User $user,
        ?int $cashSessionId = null
    ): ?OperationApproval {
        // Con una solicitud pendiente, el documento espera su decisión, cualquiera sea la política de hoy (P-4).
        if ($this->pendingFor($operation, $document)) {
            throw new OperationApprovalException(
                'Ya hay una solicitud de anulación pendiente de aprobación para este documento.',
                409,
                'OPERATION_APPROVAL_PENDING'
            );
        }

        $policy = OperationPolicy::where('operation', $operation)->first();

        if ($policy === null || $policy->mode !== ApprovalMode::SECOND_USER || ! $this->reachesThreshold($operation, $policy, $document)) {
            return null;
        }

        $approvers = $this->approvers($operation)->whereKeyNot($user->id)->get();

        if ($approvers->isEmpty()) {
            throw new OperationApprovalException(
                'La operación necesita la aprobación de otro usuario, pero no hay nadie más que pueda aprobarla. Un administrador debe cambiar la política en Configuración, Autorizaciones.',
                409,
                'OPERATION_APPROVAL_NO_APPROVER'
            );
        }

        $approval = OperationApproval::create([
            'operation' => $operation,
            'approvable_type' => $document->getMorphClass(),
            'approvable_id' => $document->getKey(),
            'status' => OperationApprovalStatus::PENDING,
            'requested_by' => $user->id,
            'requested_at' => now(),
            'reason' => $reason,
            'reason_code' => $reasonCode,
            'amount' => $operation->amountOf($document),
            'document_date' => $operation->dateOf($document),
            'cash_session_id' => $cashSessionId,
        ]);

        $this->notifications->operationApprovalRequested($approval, $user, $approvers);

        return $approval;
    }

    private function pendingFor(SensitiveOperation $operation, Model $document): bool
    {
        return OperationApproval::pending()
            ->where('operation', $operation)
            ->where('approvable_type', $document->getMorphClass())
            ->where('approvable_id', $document->getKey())
            ->exists();
    }

    /**
     * Sin umbrales, siempre. Con umbrales, basta con alcanzar uno (P-1): monto ≥ mínimo o antigüedad ≥ mínima.
     */
    private function reachesThreshold(SensitiveOperation $operation, OperationPolicy $policy, Model $document): bool
    {
        if ($policy->min_amount === null && $policy->min_age_days === null) {
            return true;
        }

        if ($policy->min_amount !== null
            && bccomp(Decimal::of($operation->amountOf($document), 2), Decimal::of($policy->min_amount, 2), 2) >= 0) {
            return true;
        }

        $date = $operation->dateOf($document);

        return $policy->min_age_days !== null
            && $date !== null
            && (int) Carbon::parse($date)->startOfDay()->diffInDays(today(), false) >= $policy->min_age_days;
    }
}
