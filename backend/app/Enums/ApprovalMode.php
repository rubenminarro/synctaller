<?php

namespace App\Enums;

/**
 * Política de una operación sensible (SEG-04): `none` la ejecuta como siempre; `second_user` la deja como solicitud
 * pendiente hasta que la apruebe otro usuario.
 */
enum ApprovalMode: string
{
    case NONE = 'none';
    case SECOND_USER = 'second_user';

    public function label(): string
    {
        return match ($this) {
            self::NONE => 'Sin aprobación',
            self::SECOND_USER => 'Aprobación de otro usuario',
        };
    }

    /**
     * @return string[]
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
