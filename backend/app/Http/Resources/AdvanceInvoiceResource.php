<?php

namespace App\Http\Resources;

use App\Enums\InvoiceStatus;
use App\Models\InvoiceItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Factura de anticipo en la lista de anticipos (COB-08, regla 24): estado de la OT, si ya se descontó en una factura
 * final vigente y la antigüedad desde la emisión.
 */
class AdvanceInvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $deduction = $this->relationLoaded('deductingItems')
            ? $this->deductingItems->first(fn (InvoiceItem $item) => in_array($item->invoice?->status, InvoiceStatus::currentStatuses(), true))
            : null;

        return [
            ...(new InvoiceResource($this->resource))->toArray($request),
            'work_order' => $this->workOrder ? [
                'id' => $this->workOrder->id,
                'code' => $this->workOrder->code,
                'status' => [
                    'value' => $this->workOrder->status?->value,
                    'label' => $this->workOrder->status?->label(),
                ],
            ] : null,
            'deducted_in' => $deduction ? [
                'id' => $deduction->invoice->id,
                'number' => $deduction->invoice->number,
                'status' => $deduction->invoice->status->value,
                'amount' => $deduction->total,
            ] : null,
            // Días desde la emisión, solo si está emitida y todavía no se descontó (regla 24).
            'age_days' => $this->status === InvoiceStatus::ISSUED && $deduction === null && $this->issue_date
                ? (int) $this->issue_date->diffInDays(now()->startOfDay())
                : null,
        ];
    }
}
