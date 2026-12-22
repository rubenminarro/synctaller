<?php

namespace App\Http\Resources;

use App\Models\Claim;
use App\Models\CollectionAction;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Gestión de cobranza (COB-06). `promise_status` lo deriva el backend (regla 11); `promise_paid` es lo pagado dentro
 * del plazo de la promesa.
 *
 * @mixin CollectionAction
 */
class CollectionActionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $promise = $this->promiseStatus();

        return [
            'id' => $this->id,
            'client' => $this->whenLoaded('client', fn () => [
                'id' => $this->client->id,
                'display_name' => $this->client->display_name,
                'document_number' => $this->client->document_number,
                'phone' => $this->client->phone,
                // ASE-02: la aseguradora vigente del cliente, o null (como en ShowClientResource).
                'insurer' => $this->client->relationLoaded('insurer') && $this->client->insurer
                    ? ['id' => $this->client->insurer->id, 'code' => $this->client->insurer->code]
                    : null,
            ]),
            'invoice' => $this->whenLoaded('invoice', fn () => $this->invoice ? [
                'id' => $this->invoice->id,
                'number' => $this->invoice->number,
                // ASE-02 (regla 10): el siniestro de la factura, si sale de un reparto.
                'claim' => self::claim($this->invoice->relationLoaded('allocation') ? $this->invoice->allocation?->claim : null),
            ] : null),
            'contacted_at' => $this->contacted_at,
            'channel' => ['value' => $this->channel->value, 'label' => $this->channel->label()],
            'result' => ['value' => $this->result->value, 'label' => $this->result->label()],
            'contact_name' => $this->contact_name,
            'notes' => $this->notes,
            'promised_amount' => $this->promised_amount,
            'promised_date' => $this->promised_date?->toDateString(),
            'promise_paid' => $promise ? $this->promisePaid() : null,
            'promise_status' => $promise ? ['value' => $promise->value, 'label' => $promise->label()] : null,
            'next_contact_date' => $this->next_contact_date?->toDateString(),
            'assigned_to' => $this->whenLoaded('assignee', fn () => self::user($this->assignee)),
            'follow_up_status' => $this->follow_up_status ? ['value' => $this->follow_up_status->value, 'label' => $this->follow_up_status->label()] : null,
            'follow_up_done_at' => $this->follow_up_done_at,
            'follow_up_done_by' => $this->whenLoaded('followUpCloser', fn () => self::user($this->followUpCloser)),
            'created_by' => $this->whenLoaded('creator', fn () => self::user($this->creator)),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * @return array{id: int, code: string, claim_number: string|null, plate: string|null}|null
     */
    private static function claim(?Claim $claim): ?array
    {
        return $claim === null ? null : [
            'id' => $claim->id,
            'code' => $claim->code,
            'claim_number' => $claim->claim_number,
            'plate' => $claim->reception?->vehicle?->plate,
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
