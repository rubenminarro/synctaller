<?php

namespace App\Enums;

/**
 * Por qué se cerró una etapa del siniestro (SIN-02, reglas 2 y 7).
 */
enum ClaimStageEndReason: string
{
    case NEXT_STAGE = 'next_stage';
    case MANUAL = 'manual';
    case CLAIM_CLOSED = 'claim_closed';
    case CLAIM_CANCELLED = 'claim_cancelled';

    public function label(): string
    {
        return match ($this) {
            self::NEXT_STAGE => 'Pasó a otra etapa',
            self::MANUAL => 'Cerrada a mano',
            self::CLAIM_CLOSED => 'Siniestro cerrado',
            self::CLAIM_CANCELLED => 'Siniestro cancelado',
        };
    }
}
