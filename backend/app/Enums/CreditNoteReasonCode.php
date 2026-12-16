<?php

namespace App\Enums;

/**
 * Motivo tipificado de una nota de crédito (FAC-03, historial 2.165). Obligatorio al registrarla; acompaña al motivo en
 * texto, que sigue obligatorio. Las notas registradas antes de FAC-03 no lo tienen.
 */
enum CreditNoteReasonCode: string
{
    case RETURN = 'return';
    case DISCOUNT = 'discount';
    case PRICE_ERROR = 'price_error';
    case SERVICE_NOT_RENDERED = 'service_not_rendered';
    case INSURER_ADJUSTMENT = 'insurer_adjustment';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::RETURN => 'Devolución',
            self::DISCOUNT => 'Descuento o bonificación',
            self::PRICE_ERROR => 'Error de precio o cantidad',
            self::SERVICE_NOT_RENDERED => 'Servicio no prestado',
            self::INSURER_ADJUSTMENT => 'Ajuste con la aseguradora',
            self::OTHER => 'Otro',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * El valor para la respuesta de la API: `{ value, label }` o `null`.
     *
     * @return array{value: string, label: string}|null
     */
    public static function present(?self $code): ?array
    {
        return $code === null ? null : ['value' => $code->value, 'label' => $code->label()];
    }
}
