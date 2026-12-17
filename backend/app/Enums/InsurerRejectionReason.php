<?php

namespace App\Enums;

/**
 * Motivo por el que la aseguradora no cubrió o recortó una línea del presupuesto (SIN-03, docs/diseno-sin-03.md,
 * regla 8). Obligatorio en las líneas `not_covered` y `partial` de las autorizaciones nuevas.
 */
enum InsurerRejectionReason: string
{
    case NOT_COVERED_BY_POLICY = 'not_covered_by_policy';
    case PRE_EXISTING_DAMAGE = 'pre_existing_damage';
    case UNRELATED_TO_CLAIM = 'unrelated_to_claim';
    case WEAR_OR_MAINTENANCE = 'wear_or_maintenance';
    case REPAIR_INSTEAD_OF_REPLACE = 'repair_instead_of_replace';
    case PRICE_ADJUSTED = 'price_adjusted';
    case QUANTITY_ADJUSTED = 'quantity_adjusted';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::NOT_COVERED_BY_POLICY => 'Fuera de la cobertura de la póliza',
            self::PRE_EXISTING_DAMAGE => 'Daño preexistente',
            self::UNRELATED_TO_CLAIM => 'No relacionado con el siniestro',
            self::WEAR_OR_MAINTENANCE => 'Desgaste o mantenimiento',
            self::REPAIR_INSTEAD_OF_REPLACE => 'Reparar en lugar de reemplazar',
            self::PRICE_ADJUSTED => 'Precio o tarifa ajustados por la aseguradora',
            self::QUANTITY_ADJUSTED => 'Cantidad o mano de obra reducida',
            self::OTHER => 'Otro',
        };
    }
}
