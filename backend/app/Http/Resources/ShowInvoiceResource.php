<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Enums\InvoiceStatus;
use App\Support\IssuerSnapshot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShowInvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => [
                'value' => $this->status?->value,
                'label' => $this->status?->label(),
            ],
            // COB-08: `standard` o `advance`. En la de anticipo, la factura final vigente que la descuenta (regla 19).
            'kind' => [
                'value' => $this->kind?->value,
                'label' => $this->kind?->label(),
            ],
            'deducted_in' => $this->when($this->isAdvance(), fn () => ($final = $this->deductingInvoice()) ? [
                'id' => $final->id,
                'number' => $final->number,
                'status' => $final->status->value,
            ] : null),
            'work_order_id' => $this->work_order_id,
            'work_order_code' => $this->whenLoaded('workOrder', fn () => $this->workOrder?->code),
            // Versión del reparto que factura (M9); null en el flujo particular.
            'allocation_id' => $this->allocation_id,
            'client_id' => $this->client_id,
            'stamp' => [
                'id' => $this->invoice_stamp_id,
                'stamp_number' => $this->stamp_number,
                'valid_from' => $this->stamp_valid_from?->toDateString(),
                'valid_until' => $this->stamp_valid_until?->toDateString(),
            ],
            // FAC-01: datos del emisor copiados al emitir; `false` en una emitida antes de FAC-01 (D-06), `null` en borrador.
            'issuer_snapshot_available' => IssuerSnapshot::available($this->issuer_snapshot, $this->status !== InvoiceStatus::DRAFT),
            'issuer' => $this->issuer_snapshot,
            'customer' => [
                'name' => $this->customer_name,
                'tax_id' => $this->customer_tax_id,
                'address' => $this->customer_address,
                'phone' => $this->customer_phone,
                'email' => $this->customer_email,
                // Datos que faltan (V10): address, phone o email. No bloquean la emisión.
                'missing' => $this->missingCustomerData(),
            ],
            'condition' => [
                'value' => $this->condition?->value,
                'label' => $this->condition?->label(),
            ],
            'issue_date' => $this->issue_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            // Emitida y dentro del mes de emisión (V19). Pagos, notas de crédito y retenciones vigentes bloquean aparte.
            'is_cancellable' => $this->status === InvoiceStatus::ISSUED && $this->isWithinCancellationPeriod(),
            'items' => InvoiceItemResource::collection($this->whenLoaded('items')),
            'totals' => [
                'exempt' => $this->total_exempt,
                'taxed_5' => $this->total_5,
                'taxed_10' => $this->total_10,
                'iva_5' => $this->iva_5,
                'iva_10' => $this->iva_10,
                'iva_total' => bcadd($this->iva_5, $this->iva_10, 2),
                'discount' => $this->discount_total,
                'total' => $this->total,
            ],
            'payment_summary' => [
                'paid_total' => $this->paidTotal(),
                'credited_total' => $this->creditedTotal(),
                // Retenciones de IVA o renta vigentes (M12): cancelan saldo sin movimiento de caja.
                'withheld_total' => $this->withheldTotal(),
                // COB-07: saldos a favor aplicados a la factura; COB-09: lo que sus notas de crédito pasaron a saldo a favor.
                'applied_credit_total' => $this->appliedCreditTotal(),
                'generated_credit_total' => $this->generatedCreditTotal(),
                'balance' => $this->balance(),
                'status' => $this->paymentStatus()?->value,
                // Retención de IVA sugerida (M12); null si la factura no admite retenciones.
                'vat_withholding_suggestion' => $this->vatWithholdingSuggestion(),
            ],
            'payments' => PaymentResource::collection($this->whenLoaded('payments')),
            // Notas de crédito emitidas fuera del sistema (P10), también las anuladas.
            'credit_notes' => InvoiceCreditNoteResource::collection($this->whenLoaded('creditNotes')),
            // Retenciones registradas (M12), también las anuladas.
            'withholdings' => InvoiceWithholdingResource::collection($this->whenLoaded('withholdings')),
            // COB-07: aplicaciones de saldos a favor recibidas y saldos a favor nacidos de la factura, también los anulados.
            'credit_applications' => ClientCreditApplicationResource::collection($this->whenLoaded('creditApplications')),
            'generated_credits' => ClientCreditResource::collection($this->whenLoaded('generatedCredits')),
            'issued_at' => $this->issued_at,
            'issued_by' => $this->issued_by,
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => $this->cancelled_by,
            'cancellation_reason' => $this->cancellation_reason,
            'cancellation_reason_code' => CancellationReasonCode::present($this->cancellation_reason_code),
            // SEG-04: la solicitud de anulación pendiente de aprobación, o null.
            'pending_approval' => OperationApprovalResource::pending($this->pendingApproval),
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
