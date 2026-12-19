<?php

namespace App\Http\Resources;

use App\Models\CardSettlement;
use App\Models\PaymentSettlement;
use Illuminate\Http\Request;

/**
 * Detalle de una liquidación de tarjeta (CON-02b): la cabecera, una línea por cobro con su comisión, sus retenciones y
 * su neto, y los adjuntos vigentes.
 *
 * @mixin CardSettlement
 */
class ShowCardSettlementResource extends CardSettlementResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'lines' => $this->lines->map(fn (PaymentSettlement $line) => [
                'id' => $line->id,
                'status' => $line->status->present(),
                'payment' => [
                    'id' => $line->payment->id,
                    'receipt_number' => $line->payment->receipt_number,
                    'payment_date' => $line->payment->payment_date?->toDateString(),
                    'amount' => $line->payment->amount,
                    'reference' => $line->payment->reference,
                    'status' => ['value' => $line->payment->status->value, 'label' => $line->payment->status->label()],
                    'invoice_id' => $line->payment->invoice_id,
                    'invoice_number' => $line->payment->invoice?->number,
                    'customer_name' => $line->payment->invoice?->customer_name,
                ],
                'commission_amount' => $line->commission_amount,
                'vat_withholding_amount' => $line->vat_withholding_amount,
                'income_withholding_amount' => $line->income_withholding_amount,
                'net_amount' => $line->credited_amount,
            ])->values()->all(),
            'documents' => CardSettlementDocumentResource::collection($this->documents)->resolve($request),
        ];
    }
}
