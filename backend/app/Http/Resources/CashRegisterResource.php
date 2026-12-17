<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CashRegisterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'is_active' => $this->is_active,
            'users' => $this->whenLoaded('users', fn () => $this->users->map(fn ($user) => [
                'id' => $user->id,
                'name' => $user->name,
                'full_name' => trim("{$user->first_name} {$user->last_name}"),
            ])->values()),
            // COB-02: la sesión sin cerrar (abierta o con el cierre pendiente de aprobación), o null.
            'current_session' => $this->whenLoaded('currentSession', fn () => $this->currentSession === null ? null : [
                'id' => $this->currentSession->id,
                'status' => ['value' => $this->currentSession->status->value, 'label' => $this->currentSession->status->label()],
                'opened_at' => $this->currentSession->opened_at,
                'opened_by' => $this->currentSession->opener === null ? null : [
                    'id' => $this->currentSession->opener->id,
                    'name' => trim("{$this->currentSession->opener->first_name} {$this->currentSession->opener->last_name}"),
                ],
            ]),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
