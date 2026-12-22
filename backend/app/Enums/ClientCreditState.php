<?php

namespace App\Enums;

/**
 * Estado calculado de un saldo a favor (COB-07, regla 5): le queda disponible, está en cero o se anuló con su origen.
 */
enum ClientCreditState: string
{
    case AVAILABLE = 'available';
    case USED = 'used';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::AVAILABLE => 'Disponible',
            self::USED => 'Usado',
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
