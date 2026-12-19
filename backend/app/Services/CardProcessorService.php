<?php

namespace App\Services;

use App\Exceptions\CardProcessorException;
use App\Models\CardProcessor;
use App\Models\CardSettlement;
use Illuminate\Support\Facades\DB;

/**
 * Procesadoras de tarjeta (CON-02b, reglas 6.49, regla 8 del diseño de CON-02). Nombre único (lo valida el Form
 * Request) y RUC opcional con dígito verificador (V10). Usada en una liquidación (también anulada), no se elimina: se
 * desactiva (`CARD_PROCESSOR_IN_USE`).
 */
class CardProcessorService
{
    private const FIELDS = ['name', 'tax_id', 'is_active', 'notes'];

    public function create(array $data): CardProcessor
    {
        return CardProcessor::create($this->attributes($data))->refresh();
    }

    public function update(CardProcessor $processor, array $data): CardProcessor
    {
        return DB::transaction(function () use ($processor, $data) {
            $processor = CardProcessor::whereKey($processor->id)->lockForUpdate()->firstOrFail();
            $processor->update($this->attributes($data));

            return $processor->refresh();
        });
    }

    public function delete(CardProcessor $processor): void
    {
        DB::transaction(function () use ($processor) {
            $processor = CardProcessor::whereKey($processor->id)->lockForUpdate()->firstOrFail();

            if (CardSettlement::where('card_processor_id', $processor->id)->exists()) {
                throw new CardProcessorException(
                    "La procesadora {$processor->name} tiene liquidaciones registradas: no se puede eliminar. Desactívela para que no se elija en liquidaciones nuevas.",
                    409,
                    'CARD_PROCESSOR_IN_USE'
                );
            }

            $processor->delete();
        });
    }

    /**
     * El nombre y el RUC se guardan sin espacios de más; un RUC vacío queda null.
     */
    private function attributes(array $data): array
    {
        $attributes = array_intersect_key($data, array_flip(self::FIELDS));

        if (isset($attributes['name']) && is_string($attributes['name'])) {
            $attributes['name'] = trim(preg_replace('/\s+/u', ' ', $attributes['name']));
        }

        if (array_key_exists('tax_id', $attributes)) {
            $taxId = trim((string) $attributes['tax_id']);
            $attributes['tax_id'] = $taxId === '' ? null : $taxId;
        }

        return $attributes;
    }
}
