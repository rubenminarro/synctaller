<?php

namespace App\Services;

use App\Enums\AuditEvent;
use App\Enums\CancellationReasonCode;
use App\Enums\CreditNoteReasonCode;
use App\Enums\CreditNoteStatus;
use App\Enums\InvoiceCondition;
use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Enums\OperationApprovalStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SensitiveOperation;
use App\Enums\TaxRate;
use App\Enums\WithholdingStatus;
use App\Enums\WithholdingTax;
use App\Models\AuditLog;
use App\Models\CreditNoteDocument;
use App\Models\Invoice;
use App\Models\InvoiceCreditNote;
use App\Models\InvoiceCreditNoteItem;
use App\Models\InvoiceItem;
use App\Models\InvoiceWithholding;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Support\Format;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Historial de una factura (FAC-06, historial 2.166): una línea de tiempo armada desde `audit_logs` con la factura y lo
 * que cuelga de ella (líneas, pagos, notas de crédito con sus líneas y adjuntos, retenciones y solicitudes de anulación).
 * Cada registro se presenta con un resumen y los campos cambiados en español; nunca la IP, el navegador ni la ruta
 * interna de un archivo, que quedan en la auditoría completa del administrador.
 */
class InvoiceHistoryService
{
    public const PER_PAGE = 25;

    /** Campos que no se muestran: identificadores internos, marcas técnicas y quién (ya va en el usuario del registro). */
    private const HIDDEN = [
        'id', 'created_at', 'updated_at', 'deleted_at', 'invoice_id', 'invoice_credit_note_id', 'invoice_item_id',
        'work_order_id', 'allocation_id', 'allocation_line_id', 'advance_invoice_id', 'client_id', 'invoice_stamp_id', 'source_type',
        'source_id', 'approvable_type', 'approvable_id', 'issuer_snapshot', 'receipt_sequence', 'registered_key', 'path',
        'sha256', 'created_by', 'issued_by', 'cancelled_by', 'registered_by', 'verified_by', 'uploaded_by', 'deleted_by',
        'requested_by', 'decided_by',
    ];

    private const LABELS = [
        'status' => 'Estado',
        'kind' => 'Tipo',
        'number' => 'Número',
        'stamp_number' => 'Timbrado',
        'stamp_valid_from' => 'Inicio de vigencia del timbrado',
        'stamp_valid_until' => 'Vencimiento del timbrado',
        'customer_name' => 'Cliente',
        'customer_tax_id' => 'RUC / CI',
        'customer_address' => 'Dirección',
        'customer_phone' => 'Teléfono',
        'customer_email' => 'Correo',
        'condition' => 'Condición',
        'due_date' => 'Vencimiento',
        'issue_date' => 'Fecha de emisión',
        'issued_at' => 'Emitida el',
        'total_exempt' => 'Exentas',
        'total_5' => 'Gravadas 5%',
        'total_10' => 'Gravadas 10%',
        'iva_5' => 'IVA 5%',
        'iva_10' => 'IVA 10%',
        'discount_total' => 'Descuento total',
        'total' => 'Total',
        'cancelled_at' => 'Anulada el',
        'cancellation_reason' => 'Motivo de la anulación',
        'cancellation_reason_code' => 'Tipo de motivo de la anulación',
        'description' => 'Descripción',
        'quantity' => 'Cantidad',
        'base_unit_price' => 'Precio unitario sin IVA',
        'base_total' => 'Total sin IVA',
        'unit_price' => 'Precio unitario',
        'discount' => 'Descuento',
        'tax_rate' => 'IVA',
        'receipt_number' => 'Recibo',
        'payment_date' => 'Fecha del pago',
        'amount' => 'Monto',
        'amount_received' => 'Recibido',
        'change_amount' => 'Vuelto',
        'method' => 'Medio',
        'reference' => 'Referencia',
        'bank' => 'Banco',
        'notes' => 'Notas',
        'reason' => 'Motivo',
        'reason_code' => 'Tipo de motivo',
        'base_amount' => 'Monto sin IVA',
        'verified_at' => 'Verificada el',
        'original_name' => 'Archivo',
        'mime' => 'Tipo',
        'size' => 'Tamaño',
        'deletion_reason' => 'Motivo de la baja',
        'tax' => 'Impuesto',
        'certificate_number' => 'Comprobante',
        'certificate_stamp_number' => 'Timbrado del comprobante',
        'withholding_date' => 'Fecha de la retención',
        'operation' => 'Operación',
        'requested_at' => 'Solicitada el',
        'document_date' => 'Fecha del documento',
        'decided_at' => 'Decidida el',
        'decision_notes' => 'Notas de la decisión',
    ];

    private const MONEY = [
        'total_exempt', 'total_5', 'total_10', 'iva_5', 'iva_10', 'discount_total', 'total', 'base_unit_price',
        'base_total', 'unit_price', 'discount', 'amount', 'amount_received', 'change_amount', 'base_amount',
    ];

    private const DATES = ['stamp_valid_from', 'stamp_valid_until', 'due_date', 'issue_date', 'payment_date', 'withholding_date', 'document_date'];

    private const DATETIMES = ['issued_at', 'cancelled_at', 'verified_at', 'requested_at', 'decided_at'];

    /** Documentos de la factura, por tipo de auditoría. */
    private array $documents = [];

    /**
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function history(Invoice $invoice, int $page = 1): LengthAwarePaginator
    {
        $this->documents = $this->documents($invoice);

        $logs = AuditLog::query()
            ->with('user')
            ->where(function (Builder $query) {
                foreach ($this->documents as $type => $models) {
                    $query->orWhere(fn (Builder $q) => $q->where('auditable_type', $type)->whereIn('auditable_id', $models->keys()->all()));
                }
            })
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);

        return $logs->through(fn (AuditLog $log) => $this->present($log, $invoice));
    }

    /**
     * @return array<string, Collection<int, Model>>
     */
    private function documents(Invoice $invoice): array
    {
        $creditNotes = InvoiceCreditNote::where('invoice_id', $invoice->id)->get()->keyBy('id');
        $payments = Payment::where('invoice_id', $invoice->id)->get()->keyBy('id');
        $withholdings = InvoiceWithholding::where('invoice_id', $invoice->id)->get()->keyBy('id');

        $approvals = OperationApproval::query()
            ->where(function (Builder $query) use ($invoice, $payments, $creditNotes, $withholdings) {
                $query->where(fn (Builder $q) => $q->where('approvable_type', $invoice->getMorphClass())->where('approvable_id', $invoice->id));

                foreach ([[Payment::class, $payments], [InvoiceCreditNote::class, $creditNotes], [InvoiceWithholding::class, $withholdings]] as [$class, $models]) {
                    if ($models->isNotEmpty()) {
                        $query->orWhere(fn (Builder $q) => $q->where('approvable_type', (new $class)->getMorphClass())->whereIn('approvable_id', $models->keys()->all()));
                    }
                }
            })
            ->get()
            ->keyBy('id');

        $documents = [
            'invoice' => collect([$invoice->id => $invoice]),
            'invoice_item' => InvoiceItem::where('invoice_id', $invoice->id)->get()->keyBy('id'),
            'payment' => $payments,
            'invoice_credit_note' => $creditNotes,
            'invoice_credit_note_item' => InvoiceCreditNoteItem::whereIn('invoice_credit_note_id', $creditNotes->keys()->all())->get()->keyBy('id'),
            'credit_note_document' => CreditNoteDocument::withTrashed()->whereIn('invoice_credit_note_id', $creditNotes->keys()->all())->get()->keyBy('id'),
            'invoice_withholding' => $withholdings,
            'operation_approval' => $approvals,
        ];

        return array_filter($documents, fn (Collection $models) => $models->isNotEmpty());
    }

    /**
     * @return array<string, mixed>
     */
    private function present(AuditLog $log, Invoice $invoice): array
    {
        $model = $this->documents[$log->auditable_type][$log->auditable_id] ?? null;
        $old = $log->old_values ?? [];
        $new = $log->new_values ?? [];
        $values = [...$old, ...$new];

        return [
            'id' => $log->id,
            'event' => ['value' => $log->event?->value, 'label' => $log->event?->label()],
            'subject' => [
                'type' => $log->auditable_type,
                'id' => $log->auditable_id,
                'label' => $this->subjectLabel($log->auditable_type, $model, $values),
            ],
            'summary' => $this->summary($log, $model, $old, $new),
            'changes' => $log->event === AuditEvent::UPDATED ? $this->changes($old, $new, $log->auditable_type) : [],
            'user' => $log->user === null ? null : ['id' => $log->user->id, 'name' => $log->user->name],
            'created_at' => $log->created_at,
        ];
    }

    private function subjectLabel(string $type, ?Model $model, array $values): string
    {
        return match ($type) {
            'invoice' => 'Factura'.($model?->number ? " {$model->number}" : ''),
            'invoice_item' => 'Línea: '.($values['description'] ?? $model?->description ?? '—'),
            'payment' => 'Pago'.($model?->receipt_number ? " {$model->receipt_number}" : ($model ? ' de '.Format::money($model->amount) : '')),
            'invoice_credit_note' => 'Nota de crédito '.($model?->number ?? '—'),
            'invoice_credit_note_item' => 'Línea de la nota '.($model?->creditNote?->number ?? '—').': '.($values['description'] ?? '—'),
            'credit_note_document' => 'Adjunto '.($model?->original_name ?? $values['original_name'] ?? '—'),
            'invoice_withholding' => 'Retención '.($model?->certificate_number ?? '—'),
            'operation_approval' => 'Solicitud de autorización',
            default => $type,
        };
    }

    private function summary(AuditLog $log, ?Model $model, array $old, array $new): string
    {
        $event = $log->event;
        $status = $new['status'] ?? null;
        $statusChanged = array_key_exists('status', $new) && ($old['status'] ?? null) !== $status;

        return match ($log->auditable_type) {
            'invoice' => match (true) {
                $event === AuditEvent::CREATED => 'Factura creada como borrador',
                $statusChanged && $status === InvoiceStatus::ISSUED->value => 'Factura emitida'.(isset($new['number']) ? " con el número {$new['number']}" : ''),
                $statusChanged && $status === InvoiceStatus::CANCELLED->value => 'Factura anulada'.$this->reason($new, 'cancellation_reason'),
                $event === AuditEvent::DELETED => 'Factura eliminada',
                default => 'Factura modificada',
            },
            'invoice_item' => match ($event) {
                AuditEvent::CREATED => 'Línea agregada: '.($new['description'] ?? '—'),
                AuditEvent::DELETED => 'Línea eliminada: '.($old['description'] ?? '—'),
                default => 'Línea modificada: '.($model?->description ?? $new['description'] ?? '—'),
            },
            'payment' => match (true) {
                $event === AuditEvent::CREATED => 'Pago registrado: '.Format::money($new['amount'] ?? 0)
                    .$this->enumSuffix(PaymentMethod::class, $new['method'] ?? null)
                    .(isset($new['receipt_number']) ? ", recibo {$new['receipt_number']}" : ''),
                $statusChanged && $status === PaymentStatus::CANCELLED->value => 'Pago anulado'.$this->reason($new, 'cancellation_reason'),
                default => 'Pago modificado',
            },
            'invoice_credit_note' => match (true) {
                $event === AuditEvent::CREATED => 'Nota de crédito '.($new['number'] ?? '—').' registrada por '.Format::money($new['total'] ?? 0),
                $statusChanged && $status === CreditNoteStatus::CANCELLED->value => 'Nota de crédito '.($model?->number ?? '').' anulada'.$this->reason($new, 'cancellation_reason'),
                ($new['verified_at'] ?? null) !== null && ($old['verified_at'] ?? null) === null => 'Nota de crédito '.($model?->number ?? '').' verificada',
                default => 'Nota de crédito '.($model?->number ?? '').' modificada',
            },
            'invoice_credit_note_item' => match ($event) {
                AuditEvent::CREATED => 'Línea acreditada en la nota '.($model?->creditNote?->number ?? '—').': '.($new['description'] ?? '—').' por '.Format::money($new['amount'] ?? 0),
                default => 'Línea de la nota de crédito modificada',
            },
            'credit_note_document' => match (true) {
                $event === AuditEvent::CREATED => 'Adjunto '.($new['original_name'] ?? '—').' subido a la nota '.($model?->creditNote?->number ?? '—'),
                $event === AuditEvent::DOWNLOADED => 'Adjunto '.($model?->original_name ?? '—').' descargado',
                $event === AuditEvent::DELETED => 'Adjunto '.($old['original_name'] ?? $model?->original_name ?? '—').' dado de baja',
                array_key_exists('deletion_reason', $new) => 'Motivo de la baja del adjunto '.($model?->original_name ?? '—').': '.$new['deletion_reason'],
                default => 'Adjunto '.($model?->original_name ?? '—').' modificado',
            },
            'invoice_withholding' => match (true) {
                $event === AuditEvent::CREATED => 'Retención'.$this->enumSuffix(WithholdingTax::class, $new['tax'] ?? null, ' de ')
                    .' registrada por '.Format::money($new['amount'] ?? 0).(isset($new['certificate_number']) ? ", comprobante {$new['certificate_number']}" : ''),
                $statusChanged && $status === WithholdingStatus::CANCELLED->value => 'Retención anulada'.$this->reason($new, 'cancellation_reason'),
                default => 'Retención modificada',
            },
            'operation_approval' => match (true) {
                $event === AuditEvent::CREATED => 'Autorización solicitada para anular '
                    .($model instanceof OperationApproval ? $model->documentLabel() : 'el documento').$this->reason($new, 'reason'),
                $statusChanged && $status === OperationApprovalStatus::APPROVED->value => 'Solicitud de autorización aprobada',
                $statusChanged && $status === OperationApprovalStatus::REJECTED->value => 'Solicitud de autorización rechazada',
                $statusChanged && $status === OperationApprovalStatus::WITHDRAWN->value => 'Solicitud de autorización retirada',
                default => 'Solicitud de autorización modificada',
            },
            default => $event?->label() ?? '—',
        };
    }

    private function reason(array $values, string $field): string
    {
        $reason = trim((string) ($values[$field] ?? ''));

        return $reason === '' ? '' : ": {$reason}";
    }

    /**
     * @param  class-string<BackedEnum>  $enum
     */
    private function enumSuffix(string $enum, mixed $value, string $prefix = ' en '): string
    {
        $case = $value === null ? null : $enum::tryFrom($value);

        if ($case === null) {
            return '';
        }

        // Las siglas quedan como están («de IVA»); las palabras, en minúscula («en efectivo»).
        $label = $case->label();

        return $prefix.($label === mb_strtoupper($label) ? $label : mb_strtolower($label));
    }

    /**
     * Campos cambiados con su nombre y sus valores en español. Solo los que muestra el historial.
     *
     * @return array<int, array{field: string, label: string, old: string|null, new: string|null}>
     */
    private function changes(array $old, array $new, string $type): array
    {
        $changes = [];

        foreach (array_keys($new) as $field) {
            if (in_array($field, self::HIDDEN, true)) {
                continue;
            }

            $changes[] = [
                'field' => $field,
                'label' => self::LABELS[$field] ?? $field,
                'old' => $this->value($field, $old[$field] ?? null, $type),
                'new' => $this->value($field, $new[$field], $type),
            ];
        }

        return $changes;
    }

    private function value(string $field, mixed $value, string $type): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (in_array($field, self::MONEY, true)) {
            return Format::money($value);
        }

        if (in_array($field, self::DATES, true) || in_array($field, self::DATETIMES, true)) {
            try {
                $date = CarbonImmutable::parse($value)->setTimezone(config('app.timezone'));

                return $date->format(in_array($field, self::DATES, true) ? 'd/m/Y' : 'd/m/Y H:i');
            } catch (Throwable) {
                return (string) $value;
            }
        }

        $enum = match ($field) {
            'status' => match ($type) {
                'invoice' => InvoiceStatus::class,
                'payment' => PaymentStatus::class,
                'invoice_credit_note' => CreditNoteStatus::class,
                'invoice_withholding' => WithholdingStatus::class,
                'operation_approval' => OperationApprovalStatus::class,
                default => null,
            },
            'condition' => InvoiceCondition::class,
            'kind' => InvoiceKind::class,
            'method' => PaymentMethod::class,
            'tax' => WithholdingTax::class,
            'tax_rate' => TaxRate::class,
            'operation' => SensitiveOperation::class,
            'cancellation_reason_code' => CancellationReasonCode::class,
            'reason_code' => $type === 'invoice_credit_note' ? CreditNoteReasonCode::class : CancellationReasonCode::class,
            default => null,
        };

        if ($enum !== null) {
            $case = $enum::tryFrom(is_numeric($value) && $field === 'tax_rate' ? (int) $value : $value);

            return $case?->label() ?? (string) $value;
        }

        if ($field === 'size' && is_numeric($value)) {
            return Format::integer((int) round($value / 1024)).' KB';
        }

        return is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
