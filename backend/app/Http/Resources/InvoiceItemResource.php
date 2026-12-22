<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source' => [
                'type' => $this->source_type,
                'id' => $this->source_id,
            ],
            'allocation_line_id' => $this->allocation_line_id,
            // COB-08: en la factura final, el anticipo que descuenta la línea (no se edita).
            'advance_invoice' => $this->advance_invoice_id === null ? null : [
                'id' => $this->advance_invoice_id,
                'number' => $this->relationLoaded('advanceInvoice') ? $this->advanceInvoice?->number : null,
            ],
            'description' => $this->description,
            'quantity' => $this->quantity,
            'tax_rate' => [
                'value' => $this->tax_rate?->value,
                'label' => $this->tax_rate?->label(),
            ],
            'base_unit_price' => $this->base_unit_price,
            'unit_price' => $this->unit_price,
            'gross_amount' => $this->grossAmount(),
            'discount' => $this->discount,
            'total' => $this->total,
        ];
    }
}
