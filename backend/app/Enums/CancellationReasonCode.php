<?php

namespace App\Enums;

/**
 * Motivo tipificado de una anulación (SEG-03, historial 2.154). Es opcional y acompaña al motivo en texto, que sigue
 * siendo obligatorio. Un único catálogo para todos los documentos anulables.
 */
enum CancellationReasonCode: string
{
    case DATA_ENTRY_ERROR = 'data_entry_error';
    case DUPLICATE = 'duplicate';
    case CLIENT_REQUEST = 'client_request';
    case WRONG_DATA = 'wrong_data';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::DATA_ENTRY_ERROR => 'Error de carga',
            self::DUPLICATE => 'Duplicado',
            self::CLIENT_REQUEST => 'Pedido del cliente',
            self::WRONG_DATA => 'Datos o monto equivocados',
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
