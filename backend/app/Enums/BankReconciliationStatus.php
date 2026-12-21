<?php

namespace App\Enums;

/**
 * Estado de una conciliación bancaria (CON-04, reglas de negocio 6.51): abierta mientras se puntea, cerrada al
 * terminar (solo lectura) o anulada (libera sus movimientos).
 */
enum BankReconciliationStatus: string
{
    case OPEN = 'open';
    case CLOSED = 'closed';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::OPEN => 'Abierta',
            self::CLOSED => 'Cerrada',
            self::CANCELLED => 'Anulada',
        };
    }

    /**
     * ¿Vigente? Abierta o cerrada: ocupa sus movimientos y su período (reglas 5 y 10).
     */
    public function isCurrent(): bool
    {
        return $this !== self::CANCELLED;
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
