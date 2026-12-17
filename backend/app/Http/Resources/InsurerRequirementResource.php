<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Requisito de una aseguradora (SIN-03, regla 12). `in_use`: tiene marcas en algún siniestro (no se elimina, se
 * desactiva).
 */
class InsurerRequirementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'insurer_id' => $this->insurer_id,
            'name' => $this->name,
            'description' => $this->description,
            'stage' => $this->stage === null ? null : [
                'value' => $this->stage->value,
                'label' => $this->stage->label(),
            ],
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            'in_use' => $this->when(isset($this->checks_count), fn () => $this->checks_count > 0),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
