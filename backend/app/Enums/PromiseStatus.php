<?php

namespace App\Enums;

/**
 * Estado de una promesa de pago (COB-06, docs/diseno-cob-cobranza.md, regla 11). No se guarda: lo deriva el backend de
 * los pagos y retenciones vigentes entre la gestión y la fecha prometida (`CollectionAction::scopeWithPromisePaid`).
 */
enum PromiseStatus: string
{
    case PENDING = 'pending';
    case KEPT = 'kept';
    case BROKEN = 'broken';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pendiente',
            self::KEPT => 'Cumplida',
            self::BROKEN => 'Incumplida',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
