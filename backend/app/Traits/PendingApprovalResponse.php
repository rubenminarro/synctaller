<?php

namespace App\Traits;

use App\Http\Resources\OperationApprovalResource;
use App\Models\OperationApproval;
use Illuminate\Http\JsonResponse;

/**
 * SEG-04: cuando la política pide la aprobación de otro usuario, la anulación no se ejecuta y responde `202` con la
 * solicitud creada. Con `none` el endpoint responde como siempre. Se usa junto con `ApiResponse`.
 */
trait PendingApprovalResponse
{
    protected function pendingApprovalResponse(
        OperationApproval $approval,
        string $message = 'La anulación quedó pendiente de aprobación: la debe aprobar otro usuario.'
    ): JsonResponse {
        return $this->successResponse(
            $message,
            new OperationApprovalResource($approval->load(['requester', 'decider', 'approvable'])),
            202
        );
    }
}
