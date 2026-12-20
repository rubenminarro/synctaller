<?php

namespace App\Enums;

/**
 * Series de códigos internos (no fiscales). El valor es la clave en
 * document_sequences.
 */
enum DocumentSeries: string
{
    case BUDGET = 'budget';
    case WORK_ORDER = 'work_order';
    case PURCHASE = 'purchase';
    case PART = 'part';
    case SERVICE = 'service';
    case DIAGNOSTIC_ITEM_TEMPLATE = 'diagnostic_item_template';
    case INSURER = 'insurer';
    case CLAIM = 'claim';
    case RECEIPT = 'receipt';
    // CON-03: lotes de pago (LOT-000001).
    case PAYMENT_BATCH = 'payment_batch';

    public function prefix(): string
    {
        return match ($this) {
            self::BUDGET => 'BUD-',
            self::WORK_ORDER => 'OT-',
            self::PURCHASE => 'COM-',
            self::PART => 'REP-',
            self::SERVICE => 'SRV-',
            self::DIAGNOSTIC_ITEM_TEMPLATE => 'DIA-',
            self::INSURER => 'ASE-',
            self::CLAIM => 'SIN-',
            self::RECEIPT => 'REC-',
            self::PAYMENT_BATCH => 'LOT-',
        };
    }

    /**
     * Tabla de los documentos de la serie.
     */
    public function table(): string
    {
        return match ($this) {
            self::BUDGET => 'budgets',
            self::WORK_ORDER => 'work_orders',
            self::PURCHASE => 'purchases',
            self::PART => 'parts',
            self::SERVICE => 'services',
            self::DIAGNOSTIC_ITEM_TEMPLATE => 'diagnostic_item_templates',
            self::INSURER => 'insurers',
            self::CLAIM => 'claims',
            self::RECEIPT => 'payments',
            self::PAYMENT_BATCH => 'payment_batches',
        };
    }

    /**
     * Columna única con el código. El recibo va en el pago, que no tiene `code`.
     */
    public function column(): string
    {
        return match ($this) {
            self::RECEIPT => 'receipt_number',
            default => 'code',
        };
    }

    /**
     * Columnas únicas que choca un código repetido. En el pago, el número y el correlativo del recibo: el motor informa
     * el primer índice que falla, que puede ser cualquiera de los dos.
     *
     * @return list<string>
     */
    public function uniqueColumns(): array
    {
        return match ($this) {
            self::RECEIPT => ['receipt_number', 'receipt_sequence'],
            default => ['code'],
        };
    }

    /**
     * Columna cuyo máximo + 1 inicia la serie en su primer uso (continuidad con los datos). Los recibos se numeraban
     * con `receipt_sequence` (solo pagos a crédito), no con el id del pago.
     */
    public function startColumn(): string
    {
        return match ($this) {
            self::RECEIPT => 'receipt_sequence',
            default => 'id',
        };
    }
}
