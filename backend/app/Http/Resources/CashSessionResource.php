<?php

namespace App\Http\Resources;

use App\Models\CashSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Sesión de caja (COB-02 a COB-04). El detalle suma el resumen que calcula `CashSessionService::summary()`: el
 * efectivo esperado y su desglose, lo registrado por medio de pago y los cheques.
 *
 * @mixin CashSession
 */
class CashSessionResource extends JsonResource
{
    /**
     * @var array<string, mixed>|null
     */
    private ?array $summary = null;

    /**
     * @param  array<string, mixed>  $summary
     */
    public function withSummary(array $summary): static
    {
        $this->summary = $summary;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cash_register' => $this->whenLoaded('register', fn () => ['id' => $this->register->id, 'name' => $this->register->name]),
            'status' => ['value' => $this->status->value, 'label' => $this->status->label()],
            'opening_amount' => $this->opening_amount,
            'opened_by' => $this->whenLoaded('opener', fn () => self::user($this->opener)),
            'opened_at' => $this->opened_at,
            'expected_cash' => $this->expected_cash,
            'counted_cash' => $this->counted_cash,
            'difference' => $this->difference,
            'difference_reason' => $this->difference_reason,
            'closed_by' => $this->whenLoaded('closer', fn () => self::user($this->closer)),
            'closed_at' => $this->closed_at,
            // SEG-04: el cierre con diferencia pendiente de aprobación, o null.
            'pending_approval' => $this->whenLoaded('pendingApproval', fn () => OperationApprovalResource::pending($this->pendingApproval)),
            'summary' => $this->when($this->summary !== null, fn () => $this->summary),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * La sesión resumida en un pago o un pago a proveedor: `{ id, cash_register_name }` o `null` (fuera de caja).
     *
     * @return array{id: int, cash_register_name: string|null}|null
     */
    public static function brief(?CashSession $session): ?array
    {
        return $session === null ? null : ['id' => $session->id, 'cash_register_name' => $session->register?->name];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private static function user(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => trim("{$user->first_name} {$user->last_name}")];
    }
}
