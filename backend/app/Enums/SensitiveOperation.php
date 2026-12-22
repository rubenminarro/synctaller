<?php

namespace App\Enums;

use App\Models\CashSession;
use App\Models\ClientCredit;
use App\Models\ClientRefund;
use App\Models\Invoice;
use App\Models\InvoiceCreditNote;
use App\Models\InvoiceWithholding;
use App\Models\Payment;
use App\Models\PaymentBatch;
use App\Models\PaymentSettlement;
use Illuminate\Database\Eloquent\Model;

/**
 * Operaciones sensibles que pueden pedir la aprobación de otro usuario (SEG-04, historial 2.156). El cierre de caja con
 * diferencia existe desde COB-04 (historial 2.171) y la acreditación de un cobro con diferencia, desde CON-02a (historial
 * 2.192, C4-D04). La anulación de un lote de pago existe desde CON-03 (historial 2.196); la devolución de dinero y la
 * baja de un saldo a favor, desde COB-07 (historial 2.202). Una operación sin documento no se puede configurar
 * (`available()`).
 */
enum SensitiveOperation: string
{
    case INVOICE_CANCEL = 'invoice_cancel';
    case PAYMENT_CANCEL = 'payment_cancel';
    case CREDIT_NOTE_CANCEL = 'credit_note_cancel';
    case WITHHOLDING_CANCEL = 'withholding_cancel';
    case CASH_SESSION_DIFFERENCE = 'cash_session_difference';
    case SETTLEMENT_DIFFERENCE = 'settlement_difference';
    case PAYMENT_BATCH_CANCEL = 'payment_batch_cancel';
    case CLIENT_REFUND = 'client_refund';
    case CLIENT_CREDIT_CANCEL = 'client_credit_cancel';

    public function label(): string
    {
        return match ($this) {
            self::INVOICE_CANCEL => 'Anular una factura',
            self::PAYMENT_CANCEL => 'Anular un pago',
            self::CREDIT_NOTE_CANCEL => 'Anular una nota de crédito',
            self::WITHHOLDING_CANCEL => 'Anular una retención',
            self::CASH_SESSION_DIFFERENCE => 'Cerrar la caja con diferencia',
            self::SETTLEMENT_DIFFERENCE => 'Acreditar un cobro con diferencia',
            self::PAYMENT_BATCH_CANCEL => 'Anular un lote de pago',
            self::CLIENT_REFUND => 'Devolver dinero',
            self::CLIENT_CREDIT_CANCEL => 'Dar de baja un saldo a favor',
        };
    }

    /**
     * ¿Existe ya la operación? Las de la Fase 2 se activan con su fase.
     */
    public function available(): bool
    {
        return $this->modelClass() !== null;
    }

    /**
     * Permiso para aprobar la solicitud (matriz de permisos, sección "Fase 0, SEG-04").
     */
    public function approvePermission(): string
    {
        return match ($this) {
            self::INVOICE_CANCEL => 'invoices.approve-cancel',
            self::PAYMENT_CANCEL => 'payments.approve-cancel',
            self::CREDIT_NOTE_CANCEL => 'invoice-credit-notes.approve-cancel',
            self::WITHHOLDING_CANCEL => 'invoice-withholdings.approve-cancel',
            self::CASH_SESSION_DIFFERENCE => 'cash-sessions.approve-difference',
            self::SETTLEMENT_DIFFERENCE => 'payment-settlements.approve-difference',
            self::PAYMENT_BATCH_CANCEL => 'payment-batches.approve-cancel',
            self::CLIENT_REFUND => 'client-refunds.approve',
            self::CLIENT_CREDIT_CANCEL => 'client-credits.approve-cancel',
        };
    }

    /**
     * Documento sobre el que se pide la operación, o `null` si todavía no existe.
     *
     * @return class-string<Model>|null
     */
    public function modelClass(): ?string
    {
        return match ($this) {
            self::INVOICE_CANCEL => Invoice::class,
            self::PAYMENT_CANCEL => Payment::class,
            self::CREDIT_NOTE_CANCEL => InvoiceCreditNote::class,
            self::WITHHOLDING_CANCEL => InvoiceWithholding::class,
            self::CASH_SESSION_DIFFERENCE => CashSession::class,
            self::SETTLEMENT_DIFFERENCE => PaymentSettlement::class,
            self::PAYMENT_BATCH_CANCEL => PaymentBatch::class,
            self::CLIENT_REFUND => ClientRefund::class,
            self::CLIENT_CREDIT_CANCEL => ClientCredit::class,
        };
    }

    /**
     * Monto del documento, para el umbral de monto.
     */
    public function amountOf(Model $document): string
    {
        return (string) match ($this) {
            self::INVOICE_CANCEL, self::CREDIT_NOTE_CANCEL => $document->total,
            // La diferencia del arqueo, en valor absoluto: sobrante o faltante.
            self::CASH_SESSION_DIFFERENCE => ltrim((string) $document->difference, '-'),
            // CON-02a: la diferencia de la acreditación, en valor absoluto: de más o de menos.
            self::SETTLEMENT_DIFFERENCE => ltrim((string) $document->difference_amount, '-'),
            // CON-03: el importe de la transferencia del lote.
            self::PAYMENT_BATCH_CANCEL => $document->transfer_amount,
            // COB-07: la baja es de lo disponible del saldo a favor.
            self::CLIENT_CREDIT_CANCEL => $document->available(),
            default => $document->amount,
        };
    }

    /**
     * Fecha del documento, para el umbral de antigüedad.
     */
    public function dateOf(Model $document): ?string
    {
        $date = match ($this) {
            self::INVOICE_CANCEL, self::CREDIT_NOTE_CANCEL => $document->issue_date,
            self::PAYMENT_CANCEL => $document->payment_date,
            self::WITHHOLDING_CANCEL => $document->withholding_date,
            self::CASH_SESSION_DIFFERENCE => $document->opened_at,
            self::SETTLEMENT_DIFFERENCE => $document->credited_on,
            self::PAYMENT_BATCH_CANCEL => $document->batch_date,
            self::CLIENT_REFUND => $document->refund_date,
            self::CLIENT_CREDIT_CANCEL => $document->credit_date,
        };

        return $date?->toDateString();
    }

    /**
     * @return string[]
     */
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
