<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\OperationApprovalStatus;
use App\Enums\SensitiveOperation;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Solicitud de una operación sensible que espera la aprobación de otro usuario (SEG-04). Guarda lo que pidió el
 * solicitante y se aplica tal cual al aprobar. Solo `pending` se decide o se retira.
 */
class OperationApproval extends Model
{
    use Auditable;

    protected $fillable = [
        'operation',
        'approvable_type',
        'approvable_id',
        'status',
        'requested_by',
        'requested_at',
        'reason',
        'reason_code',
        'amount',
        'document_date',
        'cash_session_id',
        'decided_by',
        'decided_at',
        'decision_notes',
    ];

    protected function casts(): array
    {
        return [
            'operation' => SensitiveOperation::class,
            'status' => OperationApprovalStatus::class,
            'reason_code' => CancellationReasonCode::class,
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
            'amount' => 'decimal:2',
            'document_date' => 'date',
        ];
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', OperationApprovalStatus::PENDING);
    }

    public function approvable(): MorphTo
    {
        return $this->morphTo();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by')->withTrashed();
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }

    /**
     * Sesión de caja elegida al pedir la anulación de un cobro, para su contrapartida (COB-03, regla 14).
     */
    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }

    public function auditContext(): array
    {
        return ['operation' => $this->operation?->value, 'approvable_id' => $this->approvable_id];
    }

    /**
     * La factura del documento: la propia, o aquella a la que pertenece el pago, la nota o la retención. Una sesión de
     * caja (cierre con diferencia) no tiene factura; la acreditación (CON-02a), la de su cobro.
     */
    public function invoice(): ?Invoice
    {
        $document = $this->approvable;

        return match (true) {
            $document instanceof Invoice => $document,
            // La liquidación de tarjeta (CON-02b) agrupa cobros de varias facturas: no tiene una.
            $document instanceof CashSession, $document instanceof CardSettlement, $document === null => null,
            // El lote de pago (CON-03) y su acreditación agrupan cobros de varias facturas: no tienen una.
            $document instanceof PaymentBatch, $document instanceof PaymentBatchSettlement => null,
            // El saldo a favor (COB-07) y su devolución no son de una factura.
            $document instanceof ClientCredit, $document instanceof ClientRefund => null,
            $document instanceof PaymentSettlement => $document->payment?->invoice,
            default => $document->invoice,
        };
    }

    /**
     * El documento en texto, con artículo, para los avisos: «la factura 001-001-0000001».
     */
    public function documentLabel(): string
    {
        $document = $this->approvable;
        $invoiceNumber = $this->invoice()?->number;

        return match ($this->operation) {
            SensitiveOperation::INVOICE_CANCEL => "la factura {$invoiceNumber}",
            SensitiveOperation::PAYMENT_CANCEL => ($document?->receipt_number ? "el pago con recibo {$document->receipt_number}" : "el pago #{$this->approvable_id}")
                ." de la factura {$invoiceNumber}",
            SensitiveOperation::CREDIT_NOTE_CANCEL => "la nota de crédito {$document?->number} de la factura {$invoiceNumber}",
            SensitiveOperation::WITHHOLDING_CANCEL => "la retención {$document?->certificate_number} de la factura {$invoiceNumber}",
            SensitiveOperation::CASH_SESSION_DIFFERENCE => "la sesión de {$document?->label()}",
            SensitiveOperation::PAYMENT_BATCH_CANCEL => "el lote de pago {$document?->code}",
            SensitiveOperation::CLIENT_REFUND => "la devolución {$document?->code} del saldo a favor {$document?->credit?->code}",
            SensitiveOperation::CLIENT_CREDIT_CANCEL => "el saldo a favor {$document?->code}",
            SensitiveOperation::SETTLEMENT_DIFFERENCE => $document instanceof PaymentBatchSettlement
                ? "el lote de pago {$document->batch?->code}"
                : ($document instanceof CardSettlement
                ? "la liquidación {$document->document_number} de {$document->processor?->name}"
                : ($document?->payment?->receipt_number ? "el cobro con recibo {$document->payment->receipt_number}" : "el cobro #{$document?->payment_id}")
                ." de la factura {$invoiceNumber}"),
            default => 'el documento',
        };
    }

    /**
     * Lo que se pidió, para los avisos: «anular la factura …», «cerrar con diferencia la sesión de …» (COB-04) o
     * «acreditar con diferencia el cobro …» (CON-02a).
     */
    public function actionLabel(): string
    {
        return match ($this->operation) {
            SensitiveOperation::CASH_SESSION_DIFFERENCE => "cerrar con diferencia {$this->documentLabel()}",
            SensitiveOperation::SETTLEMENT_DIFFERENCE => "acreditar con diferencia {$this->documentLabel()}",
            SensitiveOperation::CLIENT_REFUND => "registrar {$this->documentLabel()}",
            SensitiveOperation::CLIENT_CREDIT_CANCEL => "dar de baja {$this->documentLabel()}",
            default => "anular {$this->documentLabel()}",
        };
    }
}
