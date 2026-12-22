<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Models\ClientCreditApplication;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Aplicación de un saldo a favor a una factura (COB-07, reglas 6 a 8): una constancia, no un cobro.
 *
 * @mixin ClientCreditApplication
 */
class ClientCreditApplicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'client_credit' => $this->relationLoaded('credit') && $this->credit !== null
                ? ['id' => $this->credit->id, 'code' => $this->credit->code]
                : ['id' => $this->client_credit_id, 'code' => null],
            'invoice_id' => $this->invoice_id,
            'invoice_number' => $this->relationLoaded('invoice') ? $this->invoice?->number : null,
            'application_date' => $this->application_date?->toDateString(),
            'amount' => $this->amount,
            'notes' => $this->notes,
            'status' => ['value' => $this->status->value, 'label' => $this->status->label()],
            'created_by' => self::user($this->creator),
            'created_at' => $this->created_at,
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => self::user($this->canceller),
            'cancellation_reason' => $this->cancellation_reason,
            'cancellation_reason_code' => CancellationReasonCode::present($this->cancellation_reason_code),
        ];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private static function user(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => trim("{$user->first_name} {$user->last_name}")];
    }
}
