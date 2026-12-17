<?php

namespace App\Enums;

/**
 * Tipo de presupuesto (SIN-01, docs/diseno-sin-01.md, reglas 1 y 2): el complementario cuelga de un inicial.
 */
enum BudgetKind: string
{
    case INITIAL = 'initial';
    case SUPPLEMENT = 'supplement';

    public function label(): string
    {
        return match ($this) {
            self::INITIAL => 'Inicial',
            self::SUPPLEMENT => 'Complementario',
        };
    }
}
