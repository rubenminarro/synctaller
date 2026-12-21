<?php

namespace App\Enums;

/**
 * Tipo de movimiento del sistema que se concilia contra el extracto (CON-04, regla 2): la acreditación suelta de una
 * transferencia o un cheque (CON-02a), la liquidación de tarjeta (CON-02b) y la acreditación de un lote (CON-03). Las
 * filas de `payment_settlements` de una liquidación o de un lote son su detalle, no movimientos aparte.
 */
enum ReconciliationMovementType: string
{
    case PAYMENT_SETTLEMENT = 'payment_settlement';
    case CARD_SETTLEMENT = 'card_settlement';
    case PAYMENT_BATCH_SETTLEMENT = 'payment_batch_settlement';

    /**
     * Columna de `bank_reconciliation_items` que apunta al movimiento.
     */
    public function itemColumn(): string
    {
        return "{$this->value}_id";
    }

    /**
     * Clave única de la marca vigente (regla 5).
     */
    public function key(int $id): string
    {
        return "{$this->value}:{$id}";
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
