<?php

namespace App\Traits;

use App\Enums\OperationApprovalStatus;
use App\Models\OperationApproval;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * Documento cuya anulación puede quedar pendiente de aprobación (SEG-04). Hay a lo sumo una solicitud pendiente por
 * documento: `OperationPolicyService` lo controla con el documento bloqueado.
 */
trait HasPendingApproval
{
    public function pendingApproval(): MorphOne
    {
        return $this->morphOne(OperationApproval::class, 'approvable')
            ->where('status', OperationApprovalStatus::PENDING)
            ->latestOfMany();
    }
}
