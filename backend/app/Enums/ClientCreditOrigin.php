<?php

namespace App\Enums;

/**
 * Origen de un saldo a favor (COB-07, docs/diseno-cob-saldos.md, regla 1). Nunca nace a mano.
 */
enum ClientCreditOrigin: string
{
    // COB-09: la parte de una nota de crédito que supera el saldo de la factura.
    case CREDIT_NOTE = 'credit_note';
    // C4-D05: lo que una transferencia trae de más, o sin imputar.
    case PAYMENT_BATCH = 'payment_batch';

    public function label(): string
    {
        return match ($this) {
            self::CREDIT_NOTE => 'Nota de crédito',
            self::PAYMENT_BATCH => 'Lote de pago',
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
