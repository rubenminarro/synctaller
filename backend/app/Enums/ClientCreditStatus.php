<?php

namespace App\Enums;

/**
 * Estado guardado de un saldo a favor (COB-07). Se anula solo con su origen (regla 13). Que le quede disponible o esté
 * en cero se calcula (`ClientCredit::state()`).
 */
enum ClientCreditStatus: string
{
    case REGISTERED = 'registered';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::REGISTERED => 'Registrado',
            self::CANCELLED => 'Anulado',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
