<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexOperationApprovalRequest;
use App\Http\Requests\RejectOperationApprovalRequest;
use App\Http\Resources\OperationApprovalResource;
use App\Models\InvoiceCreditNote;
use App\Models\InvoiceWithholding;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Services\OperationApprovalService;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Bandeja de solicitudes de operaciones sensibles (SEG-04). Aprobar y rechazar exigen el permiso de aprobación de cada
 * operación, que comprueba el servicio; retirar, ser el solicitante.
 */
class OperationApprovalController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected OperationApprovalService $approvals
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:operation-approvals.index', only: ['index']),
            new Middleware('permission:operation-approvals.show', only: ['show']),
        ];
    }

    public function index(IndexOperationApprovalRequest $request)
    {
        $status = $request->status();

        $approvals = OperationApproval::query()
            ->with(['requester', 'decider', 'approvable' => fn (MorphTo $morph) => $morph->morphWith([
                Payment::class => ['invoice'],
                InvoiceCreditNote::class => ['invoice'],
                InvoiceWithholding::class => ['invoice'],
            ])])
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->when($request->filled('operation'), fn ($q) => $q->where('operation', $request->operation))
            ->when($request->filled('requested_by'), fn ($q) => $q->where('requested_by', $request->requested_by))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('requested_at', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('requested_at', '<=', $request->date_to))
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return $this->successResponse(
            'Solicitudes obtenidas correctamente.',
            OperationApprovalResource::collection($approvals->items()),
            200,
            [
                'pagination' => [
                    'total' => $approvals->total(),
                    'perPage' => $approvals->perPage(),
                    'currentPage' => $approvals->currentPage(),
                    'lastPage' => $approvals->lastPage(),
                ],
            ]
        );
    }

    public function show(OperationApproval $operationApproval)
    {
        return $this->successResponse(
            'Solicitud obtenida correctamente.',
            new OperationApprovalResource($this->approvals->load($operationApproval)),
            200
        );
    }

    public function approve(Request $request, OperationApproval $operationApproval)
    {
        return $this->successResponse(
            'Solicitud aprobada: la operación se ejecutó.',
            new OperationApprovalResource($this->approvals->approve($operationApproval, $request->user())),
            200
        );
    }

    public function reject(RejectOperationApprovalRequest $request, OperationApproval $operationApproval)
    {
        return $this->successResponse(
            'Solicitud rechazada.',
            new OperationApprovalResource($this->approvals->reject($operationApproval, $request->user(), $request->validated('notes'))),
            200
        );
    }

    public function withdraw(Request $request, OperationApproval $operationApproval)
    {
        return $this->successResponse(
            'Solicitud retirada.',
            new OperationApprovalResource($this->approvals->withdraw($operationApproval, $request->user())),
            200
        );
    }
}
