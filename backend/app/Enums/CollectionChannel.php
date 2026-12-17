<?php

namespace App\Enums;

/**
 * Canal de una gestión de cobranza (COB-06, docs/diseno-cob-cobranza.md, regla 8).
 */
enum CollectionChannel: string
{
    case PHONE = 'phone';
    case WHATSAPP = 'whatsapp';
    case EMAIL = 'email';
    case IN_PERSON = 'in_person';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::PHONE => 'Llamada',
            self::WHATSAPP => 'WhatsApp',
            self::EMAIL => 'Email',
            self::IN_PERSON => 'En persona',
            self::OTHER => 'Otro',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
