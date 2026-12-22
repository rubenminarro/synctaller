<?php

namespace App\Enums;

/**
 * Tipo de factura (COB-08, reglas 6.54). La de anticipo documenta lo que el cliente adelanta de una OT (C1-D01) y se
 * descuenta en la factura final; no cuenta como la factura de la OT (regla 18).
 */
enum InvoiceKind: string
{
    case STANDARD = 'standard';
    case ADVANCE = 'advance';

    public function label(): string
    {
        return match ($this) {
            self::STANDARD => 'Factura',
            self::ADVANCE => 'Factura de anticipo',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
