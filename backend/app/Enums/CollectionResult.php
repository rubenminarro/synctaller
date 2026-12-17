<?php

namespace App\Enums;

/**
 * Resultado de una gestión de cobranza (COB-06, docs/diseno-cob-cobranza.md, regla 9). Solo `promise` lleva importe y
 * fecha prometidos (regla 10).
 */
enum CollectionResult: string
{
    case PROMISE = 'promise';
    case CONTACTED = 'contacted';
    case NO_ANSWER = 'no_answer';
    case DISPUTE = 'dispute';
    case WRONG_CONTACT = 'wrong_contact';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::PROMISE => 'Promesa de pago',
            self::CONTACTED => 'Contactado, sin promesa',
            self::NO_ANSWER => 'No contesta',
            self::DISPUTE => 'Reclama o no reconoce la deuda',
            self::WRONG_CONTACT => 'Dato de contacto erróneo',
            self::OTHER => 'Otro',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
