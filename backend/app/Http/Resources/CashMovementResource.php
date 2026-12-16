<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Models\CashMovement;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Movimiento manual de una sesión de caja (COB-03): ingreso, egreso o retiro.
 *
 * @mixin CashMovement
 */
class CashMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cash_session_id' => $this->cash_session_id,
            'type' => ['value' => $this->type->value, 'label' => $this->type->label()],
            'amount' => $this->amount,
            'description' => $this->description,
            'status' => ['value' => $this->status->value, 'label' => $this->status->label()],
            'created_by' => $this->whenLoaded('creator', fn () => self::user($this->creator)),
            'created_at' => $this->created_at,
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => $this->whenLoaded('canceller', fn () => self::user($this->canceller)),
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
