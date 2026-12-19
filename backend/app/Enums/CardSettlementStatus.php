<?php

namespace App\Enums;

/**
 * Estado de una liquidación de tarjeta (CON-02b, reglas de negocio 6.49). No hay "rechazada": un cobro que la
 * procesadora no pagó se rechaza solo, como una transferencia (regla 11 del diseño).
 */
enum CardSettlementStatus: string
{
    // Con diferencia entre lo acreditado y el neto esperado, espera la aprobación de otro usuario (SEG-04).
    case AWAITING_APPROVAL = 'awaiting_approval';
    case REGISTERED = 'registered';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::AWAITING_APPROVAL => 'En aprobación',
            self::REGISTERED => 'Registrada',
            self::CANCELLED => 'Anulada',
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
