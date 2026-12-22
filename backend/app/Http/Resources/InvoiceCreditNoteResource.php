<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Enums\CreditNoteReasonCode;
use App\Support\IssuerSnapshot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Nota de crédito emitida fuera del sistema y registrada sobre una factura (P10).
 * Importes con IVA, en guaraníes, salvo la base de cada línea (sin IVA).
 */
class InvoiceCreditNoteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_id' => $this->invoice_id,
            'number' => $this->number,
            'stamp_number' => $this->stamp_number,
            'issue_date' => $this->issue_date?->format('Y-m-d'),
            'reason' => $this->reason,
            // FAC-03: obligatorio desde FAC-03; `null` en las registradas antes.
            'reason_code' => CreditNoteReasonCode::present($this->reason_code),
            // FAC-01: RUC y razón social del taller al registrarla; `false` en una registrada antes de FAC-01 (D-06).
            'issuer_snapshot_available' => IssuerSnapshot::available($this->issuer_snapshot, true),
            'issuer' => $this->issuer_snapshot,
            'status' => [
                'value' => $this->status->value,
                'label' => $this->status->label(),
            ],
            'total' => $this->total,
            'total_exempt' => $this->total_exempt,
            'total_5' => $this->total_5,
            'total_10' => $this->total_10,
            'iva_5' => $this->iva_5,
            'iva_10' => $this->iva_10,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'invoice_item_id' => $item->invoice_item_id,
                'description' => $item->description,
                'tax_rate' => $item->tax_rate->value,
                'amount' => $item->amount,
                'base_amount' => $item->base_amount,
            ])->all()),
            'registered_by' => $this->registrar === null ? null : ['id' => $this->registrar->id, 'name' => $this->registrar->name],
            // FAC-03: comparada con el documento emitido por el administrador, y sus adjuntos vigentes.
            'verified_at' => $this->verified_at,
            'verified_by' => $this->verifier === null ? null : ['id' => $this->verifier->id, 'name' => $this->verifier->name],
            'documents' => CreditNoteDocumentResource::collection($this->documents)->resolve($request),
            // COB-09: el saldo a favor que nació de la nota, o null.
            'client_credit' => ClientCreditResource::brief($this->clientCredit),
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => $this->canceller === null ? null : ['id' => $this->canceller->id, 'name' => $this->canceller->name],
            'cancellation_reason' => $this->cancellation_reason,
            'cancellation_reason_code' => CancellationReasonCode::present($this->cancellation_reason_code),
            // SEG-04: la solicitud de anulación pendiente de aprobación, o null.
            'pending_approval' => OperationApprovalResource::pending($this->pendingApproval),
            'created_at' => $this->created_at,
        ];
    }
}
