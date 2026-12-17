<?php

namespace App\Http\Resources\Concerns;

/**
 * Campos de SIN-01 (docs/diseno-sin-01.md, sección 7) comunes al listado y al detalle del presupuesto: tipo, padre y
 * envío a la aseguradora. Todos aditivos.
 */
trait BudgetLinkFields
{
    /**
     * @return array<string, mixed>
     */
    protected function linkFields(): array
    {
        return [
            'kind' => [
                'value' => $this->kind->value,
                'label' => $this->kind->label(),
            ],
            'parent_budget_id' => $this->parent_budget_id,
            'parent' => $this->whenLoaded('parent', fn () => $this->parent ? [
                'id' => $this->parent->id,
                'code' => $this->parent->code,
                'status' => $this->parent->status,
            ] : null),
            'insurer_sent_at' => $this->insurer_sent_at?->format('Y-m-d'),
            'insurer_sent_channel' => $this->insurer_sent_channel ? [
                'value' => $this->insurer_sent_channel->value,
                'label' => $this->insurer_sent_channel->label(),
            ] : null,
            'insurer_sent_by' => $this->whenLoaded('insurerSentBy', fn () => $this->insurerSentBy ? [
                'id' => $this->insurerSentBy->id,
                'name' => $this->insurerSentBy->name,
            ] : null),
        ];
    }
}
