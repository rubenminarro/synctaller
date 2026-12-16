<?php

namespace App\Services;

use App\Models\Establishment;
use Illuminate\Support\Facades\DB;

/**
 * Establecimientos con dirección propia (FAC-08, reglas 6.10). El código se fija en el alta (el Request de la edición no
 * lo acepta) y no hay baja. Editar no cambia las facturas emitidas: guardan su copia del emisor (FAC-01).
 */
class EstablishmentService
{
    public function create(array $data): Establishment
    {
        return DB::transaction(fn () => Establishment::create($data)->refresh());
    }

    public function update(Establishment $establishment, array $data): Establishment
    {
        return DB::transaction(function () use ($establishment, $data) {
            $establishment = Establishment::whereKey($establishment->id)->lockForUpdate()->firstOrFail();
            $establishment->update($data);

            return $establishment->refresh();
        });
    }
}
