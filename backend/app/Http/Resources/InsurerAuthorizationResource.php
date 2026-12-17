<?php

namespace App\Http\Resources;

use App\Models\InsurerAuthorization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Autorización de la aseguradora (M6). Importes sin IVA, como el presupuesto.
 * Cada línea trae la copia del ítem presupuestado (descripción, cantidad y
 * total) con la que se registró: el ítem puede cambiar o borrarse al reabrir.
 */
class InsurerAuthorizationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'budget_id' => $this->budget_id,
            'claim_id' => $this->claim_id,
            'version' => $this->version,
            'status' => [
                'value' => $this->status->value,
                'label' => $this->status->label(),
            ],
            'result' => [
                'value' => $this->result->value,
                'label' => $this->result->label(),
            ],
            'authorization_number' => $this->authorization_number,
            'decided_at' => $this->decided_at?->format('Y-m-d'),
            ...self::validity($this->resource),
            'channel' => [
                'value' => $this->channel->value,
                'label' => $this->channel->label(),
            ],
            'adjuster_name' => $this->adjuster_name,
            'authorized_total' => $this->authorized_total,
            'notes' => $this->notes,
            'registered_by' => $this->whenLoaded('registrar', fn () => $this->registrar
                ? ['id' => $this->registrar->id, 'name' => $this->registrar->name]
                : null),
            'superseded_by_id' => $this->superseded_by_id,
            'superseded_at' => $this->superseded_at,
            'invalidated_at' => $this->invalidated_at,
            'invalidation_reason' => $this->invalidation_reason,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'budget_item_id' => $item->budget_item_id,
                'description' => $item->description,
                'budgeted_quantity' => $item->budgeted_quantity,
                'budgeted_total' => $item->budgeted_total,
                'decision' => [
                    'value' => $item->decision->value,
                    'label' => $item->decision->label(),
                ],
                'authorized_quantity' => $item->authorized_quantity,
                'authorized_unit_price' => $item->authorized_unit_price,
                'authorized_total' => $item->authorized_total,
                // SIN-03, regla 8: null en las líneas autorizadas y en las anteriores a SIN-03.
                'rejection_reason' => $item->rejection_reason === null ? null : [
                    'value' => $item->rejection_reason->value,
                    'label' => $item->rejection_reason->label(),
                ],
                'notes' => $item->notes,
            ])->values()),
            'documents' => ClaimDocumentResource::collection($this->whenLoaded('documents')),
            'created_at' => $this->created_at,
        ];
    }

    /**
     * Vigencia (SIN-03, reglas 1 a 6): la fecha y las marcas que calcula la API. Las marcas solo valen mientras la
     * vigencia importa (autorización vigente y ninguna OT del presupuesto empezada); si no, false y null.
     *
     * @return array{valid_until: ?string, is_expired: bool, expires_soon: bool, days_to_expiry: ?int}
     */
    public static function validity(InsurerAuthorization $authorization): array
    {
        return [
            'valid_until' => $authorization->valid_until?->format('Y-m-d'),
            'is_expired' => $authorization->isExpired(),
            'expires_soon' => $authorization->expiresSoon(),
            'days_to_expiry' => $authorization->daysToExpiry(),
        ];
    }
}
