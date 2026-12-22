<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Enums\PaymentBatchStatus;
use App\Models\PaymentBatch;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lote de pago, para el listado y la bandeja de acreditaciones (CON-03, reglas 6.50). El detalle, con sus cobros y sus
 * retenciones, es `ShowPaymentBatchResource`.
 *
 * @mixin PaymentBatch
 */
class PaymentBatchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'status' => $this->status->present(),
            'client' => $this->client === null ? null : [
                'id' => $this->client->id,
                'display_name' => $this->client->display_name,
                'document_number' => $this->client->document_number,
            ],
            'method' => ['value' => $this->method->value, 'label' => $this->method->label()],
            'batch_date' => $this->batch_date?->toDateString(),
            'reference' => $this->reference,
            'bank' => $this->bank,
            'transfer_amount' => $this->transfer_amount,
            // COB-07, regla 4: lo que pasó a saldo a favor del pagador.
            'credit_remainder_amount' => $this->credit_remainder_amount,
            'notes' => $this->notes,
            'invoices_count' => $this->payments_count ?? ($this->relationLoaded('payments') ? $this->payments->count() : $this->payments()->count()),
            // La acreditación vigente, o null: pendiente de acreditar (o anulado sin acreditar).
            'settlement' => PaymentBatchSettlementResource::brief($this->settlement),
            'pending_days' => $this->settlement === null && $this->status === PaymentBatchStatus::REGISTERED ? (int) $this->batch_date->copy()->startOfDay()->diffInDays(today()) : null,
            // SEG-04: la solicitud de anulación pendiente de aprobación, o null.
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
     * Resumen para la clave `payment_batch` del cobro y de la retención: el lote, o `null`.
     *
     * @return array{id: int, code: string}|null
     */
    public static function brief(?int $id, ?PaymentBatch $batch): ?array
    {
        return $id === null ? null : ['id' => $id, 'code' => $batch?->code];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    protected static function user(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => "{$user->first_name} {$user->last_name}"];
    }
}
