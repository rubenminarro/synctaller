<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceStampResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'stamp_number' => $this->stamp_number,
            'establishment' => $this->establishment,
            'expedition_point' => $this->expedition_point,
            // FAC-08: datos vigentes del establecimiento, si está registrado; `null` en la casa matriz.
            'establishment_detail' => $this->establishmentRecord ? [
                'id' => $this->establishmentRecord->id,
                'name' => $this->establishmentRecord->name,
                'address' => $this->establishmentRecord->address,
                'city' => $this->establishmentRecord->city,
            ] : null,
            'valid_from' => $this->valid_from?->toDateString(),
            'valid_until' => $this->valid_until?->toDateString(),
            'next_number' => $this->next_number,
            'next_invoice_number' => $this->formatNumber($this->next_number),
            // FAC-02: datos de uso del rango y alertas según los umbrales del taller.
            'first_number' => $this->first_number,
            'last_number' => $this->last_number,
            'last_used_number' => $this->lastUsedNumber(),
            'available_numbers' => $this->availableNumbers(),
            'usage_percent' => $this->usagePercent(),
            'days_to_expiry' => $this->daysToExpiry(),
            'alerts' => [
                'expiry' => $this->expiryAlertDue(),
                'usage' => $this->usageAlertDue(),
            ],
            'is_active' => $this->is_active,
            'is_valid_today' => $this->isValidOn(now()),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
