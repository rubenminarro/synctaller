<?php

namespace App\Enums;

/**
 * Movimiento manual de efectivo de una sesión de caja (COB-03, reglas 6.41). El retiro es efectivo que sale hacia la
 * caja fuerte o el banco: no es un gasto.
 */
enum CashMovementType: string
{
    case INCOME = 'income';
    case EXPENSE = 'expense';
    case WITHDRAWAL = 'withdrawal';

    public function label(): string
    {
        return match ($this) {
            self::INCOME => 'Ingreso',
            self::EXPENSE => 'Egreso',
            self::WITHDRAWAL => 'Retiro',
        };
    }

    /**
     * ¿Suma al efectivo de la caja? Los egresos y los retiros restan.
     */
    public function addsCash(): bool
    {
        return $this === self::INCOME;
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
