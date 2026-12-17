<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\InsurerRequirementRequest;
use App\Http\Resources\InsurerRequirementResource;
use App\Models\Insurer;
use App\Models\InsurerRequirement;
use App\Services\InsurerRequirementService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Requisitos de una aseguradora (insurers/{insurer}/requirements, con scopeBindings; SIN-03, docs/diseno-sin-03.md).
 */
class InsurerRequirementController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected InsurerRequirementService $requirementService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:insurer-requirements.index', only: ['index']),
            new Middleware('permission:insurer-requirements.store', only: ['store']),
            new Middleware('permission:insurer-requirements.update', only: ['update']),
            new Middleware('permission:insurer-requirements.destroy', only: ['destroy']),
        ];
    }

    public function index(Insurer $insurer)
    {
        return $this->successResponse(
            'Requisitos de la aseguradora obtenidos correctamente.',
            InsurerRequirementResource::collection($this->requirementService->list($insurer)),
            200
        );
    }

    public function store(InsurerRequirementRequest $request, Insurer $insurer)
    {
        return $this->successResponse(
            'Requisito creado correctamente.',
            new InsurerRequirementResource($this->requirementService->create($insurer, $request->validated())),
            201
        );
    }

    public function update(InsurerRequirementRequest $request, Insurer $insurer, InsurerRequirement $requirement)
    {
        return $this->successResponse(
            'Requisito actualizado correctamente.',
            new InsurerRequirementResource($this->requirementService->update($requirement, $request->validated())),
            200
        );
    }

    public function destroy(Insurer $insurer, InsurerRequirement $requirement)
    {
        $this->requirementService->delete($requirement);

        return $this->successResponse('Requisito eliminado correctamente.', null, 200);
    }
}
