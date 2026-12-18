<?php

namespace App\Enums;

/**
 * Estado de la acreditación de un cobro (CON-02, reglas de negocio 6.49). Un cobro sin acreditación vigente está
 * pendiente: ese estado no se guarda (P-2 del diseño).
 */
enum PaymentSettlementStatus: string
{
    // Confirmación con diferencia que espera la aprobación de otro usuario (SEG-04).
    case AWAITING_APPROVAL = 'awaiting_approval';
    case CONFIRMED = 'confirmed';
    case REJECTED = 'rejected';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::AWAITING_APPROVAL => 'En aprobación',
            self::CONFIRMED => 'Acreditada',
            self::REJECTED => 'Rechazada',
            self::CANCELLED => 'Anulada',
        };
    }

    /**
     * ¿Ocupa el cobro? Todas menos la anulada.
     */
    public function isOpen(): bool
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
