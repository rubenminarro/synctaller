<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Enums\PaymentBatchStatus;
use App\Enums\PaymentSettlementStatus;
use App\Models\PaymentBatchSettlement;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Acreditación de un lote de pago (CON-03, regla 11). La diferencia la calcula el backend: acreditado + gastos
 * bancarios − importe de la transferencia.
 *
 * @mixin PaymentBatchSettlement
 */
class PaymentBatchSettlementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $batch = $this->relationLoaded('batch') ? $this->batch : null;

        return [
            'id' => $this->id,
            'status' => $this->status->present(),
            'payment_batch' => $batch === null ? ['id' => $this->payment_batch_id] : [
                'id' => $batch->id,
                'code' => $batch->code,
                'transfer_amount' => $batch->transfer_amount,
                'client_name' => $batch->client?->display_name,
                'status' => $batch->status->present(),
            ],
            'bank_account' => $this->bankAccount === null ? null : [
                'id' => $this->bankAccount->id,
                'name' => $this->bankAccount->name,
                'bank_name' => $this->bankAccount->bank_name,
                'account_number' => $this->bankAccount->account_number,
            ],
            'credited_on' => $this->credited_on?->toDateString(),
            'credited_amount' => $this->credited_amount,
            'bank_charges' => $this->bank_charges,
            'difference_amount' => $this->difference_amount,
            'difference_reason' => $this->difference_reason,
            'rejection_reason' => $this->rejection_reason,
            'notes' => $this->notes,
            // Rechazada con el lote todavía registrado: el administrador tiene que anular el lote (regla 13).
            'batch_needs_cancel' => $batch !== null && $this->status === PaymentSettlementStatus::REJECTED && $batch->status === PaymentBatchStatus::REGISTERED,
            // SEG-04: la solicitud de aprobación de la diferencia, mientras espera.
            // CON-04: la conciliación vigente que marcó la acreditación, o null. Mientras esté conciliada no se anula.
            'reconciliation' => BankReconciliationResource::brief($this->reconciliationItem?->reconciliation),
            'pending_approval' => OperationApprovalResource::pending($this->pendingApproval),
            'created_by' => self::user($this->creator),
            'created_at' => $this->created_at,
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => self::user($this->canceller),
            'cancellation_reason' => $this->cancellation_reason,
            'cancellation_reason_code' => CancellationReasonCode::present($this->cancellation_reason_code),
        ];
    }

    /**
     * Resumen para la clave `settlement` del lote: la acreditación vigente, o `null` si está pendiente.
     *
     * @return array{id: int, status: array{value: string, label: string}, credited_on: string|null, bank_account_name: string|null}|null
     */
    public static function brief(?PaymentBatchSettlement $settlement): ?array
    {
        return $settlement === null ? null : [
            'id' => $settlement->id,
            'status' => $settlement->status->present(),
            'credited_on' => $settlement->credited_on?->toDateString(),
            'bank_account_name' => $settlement->bankAccount?->name,
        ];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private static function user(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => "{$user->first_name} {$user->last_name}"];
    }
}
