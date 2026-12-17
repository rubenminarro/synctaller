<?php

namespace App\Http\Controllers\Api;

use App\Enums\ClaimStage;
use App\Http\Controllers\Controller;
use App\Http\Requests\ClaimStageBoardRequest;
use App\Http\Requests\StoreClaimStageRequest;
use App\Http\Requests\UpdateClaimStageRequest;
use App\Http\Resources\ClaimStageEventResource;
use App\Models\Claim;
use App\Models\ClaimStageEvent;
use App\Models\User;
use App\Services\ClaimStageService;
use App\Services\InsurerAuthorizationService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Etapas del siniestro y tablero (SIN-02, docs/diseno-sin-02.md, sección 6).
 */
class ClaimStageController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected ClaimStageService $stageService,
        protected InsurerAuthorizationService $authorizations
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:claim-stages.index', only: ['index', 'board']),
            new Middleware('permission:claim-stages.store', only: ['store', 'assignees']),
            new Middleware('permission:claim-stages.update', only: ['update', 'close']),
        ];
    }

    public function index(Claim $claim)
    {
        $events = $claim->stages()->with(['assignee', 'starter', 'ender', 'documents'])->get();
        $open = $events->first(fn (ClaimStageEvent $event) => $event->isOpen());
        $markers = $this->stageService->markers($claim, $open);

        return $this->successResponse('Etapas del siniestro obtenidas correctamente.', [
            'claim_status' => ['value' => $claim->status->value, 'label' => $claim->status->label()],
            'current' => $open === null ? null : new ClaimStageEventResource($open),
            'suggested_stage' => $this->stageValue($markers['suggested_stage']),
            'stage_mismatch' => $markers['stage_mismatch'],
            'follow_up_overdue' => $markers['follow_up_overdue'],
            'events' => ClaimStageEventResource::collection($events),
        ], 200);
    }

    public function store(StoreClaimStageRequest $request, Claim $claim)
    {
        $event = $this->stageService->start($claim, $request->validated(), $request->user());

        return $this->successResponse('Etapa registrada correctamente.', new ClaimStageEventResource($event), 201);
    }

    public function update(UpdateClaimStageRequest $request, Claim $claim, ClaimStageEvent $stage)
    {
        $this->ensureBelongs($claim, $stage);
        $event = $this->stageService->update($stage, $request->validated());

        return $this->successResponse('Etapa actualizada correctamente.', new ClaimStageEventResource($event), 200);
    }

    public function close(Request $request, Claim $claim, ClaimStageEvent $stage)
    {
        $this->ensureBelongs($claim, $stage);
        $event = $this->stageService->close($stage, $request->user());

        return $this->successResponse('Etapa cerrada correctamente.', new ClaimStageEventResource($event), 200);
    }

    public function board(ClaimStageBoardRequest $request)
    {
        $rows = $this->stageService->board([
            'assigned_to' => $request->validated('assigned_to'),
            'insurer_id' => $request->validated('insurer_id'),
            'overdue' => $request->boolean('overdue'),
        ]);
        // SIN-03, regla 6: marcador de autorización vencida.
        $expired = $this->authorizations->expiredForClaims($rows->map(fn (array $row) => $row['claim']->id)->all())
            ->pluck('claim_id')->flip();

        return $this->successResponse('Tablero de siniestros obtenido correctamente.', $rows->map(fn (array $row) => [
            'claim' => [
                'id' => $row['claim']->id,
                'code' => $row['claim']->code,
                'claim_number' => $row['claim']->claim_number,
                'plate' => $row['claim']->reception?->vehicle?->plate,
                'insurer' => $row['claim']->insurer === null ? null : [
                    'id' => $row['claim']->insurer->id,
                    'name' => $row['claim']->insurer->client?->display_name,
                ],
            ],
            'current' => $row['stage'] === null ? null : new ClaimStageEventResource($row['stage']),
            'suggested_stage' => $this->stageValue($row['suggested_stage']),
            'stage_mismatch' => $row['stage_mismatch'],
            'follow_up_overdue' => $row['follow_up_overdue'],
            'authorization_expired' => $expired->has($row['claim']->id),
        ])->values(), 200);
    }

    /**
     * Usuarios que pueden ser responsables (regla 4): los activos con `claim-stages.store`.
     */
    public function assignees()
    {
        $users = User::permission('claim-stages.store')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->map(fn (User $user) => ['id' => $user->id, 'name' => trim("{$user->first_name} {$user->last_name}")])
            ->values();

        return $this->successResponse('Responsables obtenidos correctamente.', $users, 200);
    }

    private function ensureBelongs(Claim $claim, ClaimStageEvent $stage): void
    {
        abort_if($stage->claim_id !== $claim->id, 404);
    }

    private function stageValue(?ClaimStage $stage): ?array
    {
        return $stage === null ? null : ['value' => $stage->value, 'label' => $stage->label()];
    }
}
