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

    public function auditContext(): array
    {
        return ['operation' => $this->operation?->value, 'approvable_id' => $this->approvable_id];
    }

    /**
     * La factura del documento: la propia, o aquella a la que pertenece el pago, la nota o la retención.
     */
    public function invoice(): ?Invoice
    {
        $document = $this->approvable;

        return $document instanceof Invoice ? $document : $document?->invoice;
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
            default => 'el documento',
        };
    }
}
