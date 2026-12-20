<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_id' => $this->invoice_id,
            'invoice_number' => $this->whenLoaded('invoice', fn () => $this->invoice?->number),
            'customer_name' => $this->whenLoaded('invoice', fn () => $this->invoice?->customer_name),
            'receipt_number' => $this->receipt_number,
            'payment_date' => $this->payment_date?->toDateString(),
            'amount' => $this->amount,
            'change_amount' => $this->change_amount,
            'method' => [
                'value' => $this->method?->value,
                'label' => $this->method?->label(),
            ],
            'reference' => $this->reference,
            'status' => [
                'value' => $this->status?->value,
                'label' => $this->status?->label(),
            ],
            // COB-03: la caja del registro y de la anulación, o null (fuera de caja).
            'cash_session' => CashSessionResource::brief($this->cashSession),
            'cancel_cash_session' => CashSessionResource::brief($this->cancelCashSession),
            // CON-02a: la acreditación vigente, o null (pendiente de acreditar, o efectivo).
            'settlement' => PaymentSettlementResource::brief($this->settlement),
            // CON-03: el lote de pago del cobro, o null. Un cobro de un lote no se anula ni se acredita suelto.
            'payment_batch' => PaymentBatchResource::brief($this->payment_batch_id, $this->payment_batch_id === null ? null : $this->batch),
            'created_at' => $this->created_at,
        ];
    }
}
