<?php

namespace App\Enums;

/**
 * Seguimiento de una gestión de cobranza con próximo contacto (COB-06, docs/diseno-cob-cobranza.md, regla 13). Un
 * seguimiento hecho no vuelve a pendiente.
 */
enum FollowUpStatus: string
{
    case PENDING = 'pending';
    case DONE = 'done';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pendiente',
            self::DONE => 'Hecho',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
