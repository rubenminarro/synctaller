<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShowPaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'receipt_number' => $this->receipt_number,
            'payment_date' => $this->payment_date?->toDateString(),
            'amount' => $this->amount,
            'amount_received' => $this->amount_received,
            'change_amount' => $this->change_amount,
            'method' => [
                'value' => $this->method?->value,
                'label' => $this->method?->label(),
            ],
            'reference' => $this->reference,
            'bank' => $this->bank,
            'notes' => $this->notes,
            'status' => [
                'value' => $this->status?->value,
                'label' => $this->status?->label(),
            ],
            'invoice' => $this->whenLoaded('invoice', fn () => [
                'id' => $this->invoice->id,
                'number' => $this->invoice->number,
                'customer_name' => $this->invoice->customer_name,
                'condition' => $this->invoice->condition?->value,
                'total' => $this->invoice->total,
                'paid_total' => $this->invoice->paidTotal(),
                'balance' => $this->invoice->balance(),
                'payment_status' => $this->invoice->paymentStatus()?->value,
            ]),
            'created_by' => $this->created_by,
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => $this->cancelled_by,
            'cancellation_reason' => $this->cancellation_reason,
            'cancellation_reason_code' => CancellationReasonCode::present($this->cancellation_reason_code),
            // SEG-04: la solicitud de anulación pendiente de aprobación, o null.
            'pending_approval' => OperationApprovalResource::pending($this->pendingApproval),
            // COB-03: la caja del registro y de la anulación, o null (fuera de caja).
            'cash_session' => CashSessionResource::brief($this->cashSession),
            'cancel_cash_session' => CashSessionResource::brief($this->cancelCashSession),
            // CON-02a: la acreditación vigente, o null (pendiente de acreditar, o efectivo).
            'settlement' => PaymentSettlementResource::brief($this->settlement),
            // CON-03: el lote de pago del cobro, o null. Un cobro de un lote no se anula ni se acredita suelto.
            'payment_batch' => PaymentBatchResource::brief($this->payment_batch_id, $this->payment_batch_id === null ? null : $this->batch),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
