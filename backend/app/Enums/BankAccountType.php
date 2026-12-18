<?php

namespace App\Enums;

/**
 * Tipo de una cuenta bancaria del taller (CON-01, reglas 6.48).
 */
enum BankAccountType: string
{
    case CHECKING = 'checking';
    case SAVINGS = 'savings';

    public function label(): string
    {
        return match ($this) {
            self::CHECKING => 'Cuenta corriente',
            self::SAVINGS => 'Caja de ahorro',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
