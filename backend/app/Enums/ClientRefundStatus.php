<?php

namespace App\Enums;

/**
 * Estado de una devolución de dinero (COB-07, reglas 9 a 12). Con la política `client_refund` (SEG-04) queda en
 * aprobación hasta que otro usuario decida: rechazada o retirada, el dinero nunca salió.
 */
enum ClientRefundStatus: string
{
    case AWAITING_APPROVAL = 'awaiting_approval';
    case REGISTERED = 'registered';
    case REJECTED = 'rejected';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::AWAITING_APPROVAL => 'En aprobación',
            self::REGISTERED => 'Registrada',
            self::REJECTED => 'No aprobada',
            self::CANCELLED => 'Anulada',
        };
    }

    /**
     * ¿Ocupa el saldo a favor? La registrada y la que espera la aprobación (reserva el importe).
     */
    public function holdsCredit(): bool
    {
        return $this === self::AWAITING_APPROVAL || $this === self::REGISTERED;
    }

    /**
     * Estados que ocupan el saldo a favor.
     *
     * @return list<self>
     */
    public static function holding(): array
    {
        return [self::AWAITING_APPROVAL, self::REGISTERED];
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
