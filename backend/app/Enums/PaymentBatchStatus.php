<?php

namespace App\Enums;

/**
 * Estado de un lote de pago (CON-03, reglas de negocio 6.50). Se anula entero, con todos sus cobros y retenciones
 * (regla 9 del diseño).
 */
enum PaymentBatchStatus: string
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

    /**
     * @return array{value: string, label: string}
     */
    public function present(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
