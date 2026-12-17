<?php

namespace App\Services;

use App\Enums\CancellationReasonCode;
use App\Enums\ClaimStageEndReason;
use App\Enums\ClaimStatus;
use App\Models\Claim;
use App\Models\ClaimStageEvent;
use App\Models\Reception;

/**
 * Estado del siniestro según la recepción, dentro de la transacción del evento:
 * se cierra al entregar, se reabre al anular la entrega y se cancela con la
 * recepción. Sin dependencias para que lo usen ReceptionStatusService y
 * VehicleDeliveryService (ClaimService depende de ellos).
 */
class ClaimStatusService
{
    public function receptionDelivered(Reception $reception): void
    {
        $claim = $this->currentClaim($reception);
        if ($claim === null) {
            return;
        }

        $claim->update(['status' => ClaimStatus::CLOSED, 'closed_at' => now()]);
        // SIN-02 (regla 7): la etapa abierta se cierra con el siniestro.
        ClaimStageEvent::closeOpenFor($claim->id, ClaimStageEndReason::CLAIM_CLOSED);
    }

    public function deliveryCancelled(Reception $reception): void
    {
        $claim = $this->currentClaim($reception);

        if ($claim?->status === ClaimStatus::CLOSED) {
            $claim->update(['status' => ClaimStatus::OPEN, 'closed_at' => null]);
            $this->reopenStageClosedByDelivery($claim);
        }
    }

    /**
     * SIN-02 (regla 8, P-4): al reabrirse el siniestro vuelve la etapa que se cerró con la entrega, si no hay otra abierta.
     */
    private function reopenStageClosedByDelivery(Claim $claim): void
    {
        if (ClaimStageEvent::where('claim_id', $claim->id)->whereNull('ended_at')->exists()) {
            return;
        }

        $last = ClaimStageEvent::where('claim_id', $claim->id)->orderByDesc('ended_at')->orderByDesc('id')->first();

        if ($last?->end_reason === ClaimStageEndReason::CLAIM_CLOSED) {
            $last->update(['ended_at' => null, 'end_reason' => null, 'ended_by' => null]);
        }
    }

    public function receptionCancelled(Reception $reception, string $reason, int $userId, ?CancellationReasonCode $reasonCode = null): void
    {
        $claim = $this->currentClaim($reception);
        if ($claim === null) {
            return;
        }

        $claim->update([
            'status' => ClaimStatus::CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by' => $userId,
            'cancellation_reason' => "Recepción cancelada: {$reason}",
            'cancellation_reason_code' => $reasonCode,
        ]);
        ClaimStageEvent::closeOpenFor($claim->id, ClaimStageEndReason::CLAIM_CANCELLED);
    }

    private function currentClaim(Reception $reception): ?Claim
    {
        return Claim::where('reception_id', $reception->id)
            ->where('status', '!=', ClaimStatus::CANCELLED)
            ->lockForUpdate()
            ->first();
    }
}
