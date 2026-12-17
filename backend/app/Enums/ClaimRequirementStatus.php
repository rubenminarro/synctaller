<?php

namespace App\Enums;

/**
 * Marca de un requisito de la aseguradora en un siniestro (SIN-03, regla 14). `pending` no se guarda: es la falta de
 * marca.
 */
enum ClaimRequirementStatus: string
{
    case PENDING = 'pending';
    case DONE = 'done';
    case NOT_APPLICABLE = 'not_applicable';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pendiente',
            self::DONE => 'Cumplido',
            self::NOT_APPLICABLE => 'No corresponde',
        };
    }
}
