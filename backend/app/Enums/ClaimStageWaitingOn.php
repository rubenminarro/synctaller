<?php

namespace App\Enums;

/**
 * A quién se espera en una etapa del siniestro (SIN-02, regla 3).
 */
enum ClaimStageWaitingOn: string
{
    case INSURER = 'insurer';
    case ADJUSTER = 'adjuster';
    case OWNER = 'owner';
    case SUPPLIER = 'supplier';
    case WORKSHOP = 'workshop';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::INSURER => 'Aseguradora',
            self::ADJUSTER => 'Perito',
            self::OWNER => 'Dueño',
            self::SUPPLIER => 'Proveedor',
            self::WORKSHOP => 'Taller',
            self::OTHER => 'Otro',
        };
    }
}
