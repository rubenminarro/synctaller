<?php

namespace App\Http\Controllers\Api;

use App\Enums\ClaimRequirementStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\MarkClaimRequirementRequest;
use App\Models\Claim;
use App\Models\ClaimRequirementCheck;
use App\Models\InsurerRequirement;
use App\Services\InsurerRequirementService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Lista de control de los requisitos de la aseguradora en el siniestro (SIN-03, docs/diseno-sin-03.md, reglas 14 a 17).
 * Solo informativa: nada se bloquea (D-11).
 */
class ClaimRequirementController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected InsurerRequirementService $requirementService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:insurer-requirements.index', only: ['index']),
            new Middleware('permission:claims.update', only: ['update']),
        ];
    }

    public function index(Claim $claim)
    {
        $checklist = $this->requirementService->checklist($claim);

        return $this->successResponse('Requisitos del siniestro obtenidos correctamente.', [
            'claim_status' => ['value' => $claim->status->value, 'label' => $claim->status->label()],
            'pending_count' => $checklist['pending_count'],
            'requirements' => $checklist['rows']->map(fn (array $row) => $this->row($row['requirement'], $row['check']))->values(),
        ], 200);
    }

    public function update(MarkClaimRequirementRequest $request, Claim $claim, InsurerRequirement $requirement)
    {
        $check = $this->requirementService->mark($claim, $requirement, $request->validated(), $request->user());

        return $this->successResponse('Requisito marcado correctamente.', $this->row($requirement, $check), 200);
    }

    private function row(InsurerRequirement $requirement, ?ClaimRequirementCheck $check): array
    {
        $status = $check?->status ?? ClaimRequirementStatus::PENDING;

        return [
            'requirement' => [
                'id' => $requirement->id,
                'name' => $requirement->name,
                'description' => $requirement->description,
                'stage' => $requirement->stage === null ? null : ['value' => $requirement->stage->value, 'label' => $requirement->stage->label()],
                'is_active' => $requirement->is_active,
            ],
            'status' => ['value' => $status->value, 'label' => $status->label()],
            'notes' => $check?->notes,
            'document' => $check?->document === null ? null : [
                'id' => $check->document->id,
                'original_name' => $check->document->original_name,
                'type' => ['value' => $check->document->type->value, 'label' => $check->document->type->label()],
            ],
            'checked_by' => $check?->checker === null ? null : ['id' => $check->checker->id, 'name' => $check->checker->name],
            'checked_at' => $check?->checked_at,
        ];
    }
}
