<?php

namespace App\Enums;

/**
 * Etapa operativa del siniestro (SIN-02, docs/diseno-sin-02.md, regla 1). No cambia el estado del siniestro.
 */
enum ClaimStage: string
{
    case INSPECTION = 'inspection';
    case QUOTE = 'quote';
    case INSURER_AUTHORIZATION = 'insurer_authorization';
    case OWNER_ACCEPTANCE = 'owner_acceptance';
    case PARTS = 'parts';
    case REPAIR = 'repair';
    case BILLING = 'billing';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::INSPECTION => 'Inspección del perito',
            self::QUOTE => 'Presupuesto',
            self::INSURER_AUTHORIZATION => 'Autorización de la aseguradora',
            self::OWNER_ACCEPTANCE => 'Aceptación del dueño',
            self::PARTS => 'Espera de repuestos',
            self::REPAIR => 'Reparación',
            self::BILLING => 'Facturación y entrega',
            self::OTHER => 'Otra',
        };
    }
}
