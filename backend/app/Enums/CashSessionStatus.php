<?php

namespace App\Enums;

/**
 * Estados de una sesión de caja (COB-02, reglas 6.41): `open` → `closing` (cierre con diferencia pendiente de
 * aprobación, SEG-04) → `closed`. Una sesión cerrada no se reabre.
 */
enum CashSessionStatus: string
{
    case OPEN = 'open';
    case CLOSING = 'closing';
    case CLOSED = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::OPEN => 'Abierta',
            self::CLOSING => 'Cierre pendiente de aprobación',
            self::CLOSED => 'Cerrada',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
