<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Retención de IVA o renta registrada sobre una factura a crédito (M12). Importe
 * del comprobante, en guaraníes.
 */
class InvoiceWithholdingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_id' => $this->invoice_id,
            'tax' => [
                'value' => $this->tax->value,
                'label' => $this->tax->label(),
            ],
            'amount' => $this->amount,
            'certificate_number' => $this->certificate_number,
            'certificate_stamp_number' => $this->certificate_stamp_number,
            'withholding_date' => $this->withholding_date?->format('Y-m-d'),
            'status' => [
                'value' => $this->status->value,
                'label' => $this->status->label(),
            ],
            'registered_by' => $this->registrar === null ? null : ['id' => $this->registrar->id, 'name' => $this->registrar->name],
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => $this->canceller === null ? null : ['id' => $this->canceller->id, 'name' => $this->canceller->name],
            'cancellation_reason' => $this->cancellation_reason,
            'cancellation_reason_code' => CancellationReasonCode::present($this->cancellation_reason_code),
            // SEG-04: la solicitud de anulación pendiente de aprobación, o null.
            'pending_approval' => OperationApprovalResource::pending($this->pendingApproval),
            // CON-03: el lote de pago de la retención, o null. Una retención de un lote no se anula suelta.
            'payment_batch' => PaymentBatchResource::brief($this->payment_batch_id, $this->payment_batch_id === null ? null : $this->batch),
            'created_at' => $this->created_at,
        ];
    }
}
