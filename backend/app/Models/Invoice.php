<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\CreditNoteStatus;
use App\Enums\InvoiceCondition;
use App\Enums\InvoicePaymentStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\WithholdingStatus;
use App\Enums\WithholdingTax;
use App\Exceptions\InvoiceException;
use App\Support\Decimal;
use App\Traits\Auditable;
use App\Traits\HasPendingApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Factura de una OT completada. Precios con IVA incluido, importes en guaraníes.
 */
class Invoice extends Model
{
    use Auditable, HasPendingApproval;

    /**
     * Campos que pueden cambiar una vez emitida (solo la anulación).
     */
    private const CANCELLATION_FIELDS = ['status', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'cancellation_reason_code', 'updated_at'];

    protected $fillable = [
        'work_order_id',
        'allocation_id',
        'client_id',
        'status',
        'invoice_stamp_id',
        'stamp_number',
        'stamp_valid_from',
        'stamp_valid_until',
        'number',
        'customer_name',
        'customer_tax_id',
        'customer_address',
        'issuer_snapshot',
        'customer_phone',
        'customer_email',
        'condition',
        'due_date',
        'total_exempt',
        'total_5',
        'total_10',
        'iva_5',
        'iva_10',
        'discount_total',
        'total',
        'created_by',
        'issue_date',
        'issued_at',
        'issued_by',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'cancellation_reason_code',
    ];

    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'condition' => InvoiceCondition::class,
            'stamp_valid_from' => 'date',
            'stamp_valid_until' => 'date',
            'issuer_snapshot' => 'array',
            'due_date' => 'date',
            'issue_date' => 'date',
            'issued_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
            'total_exempt' => 'decimal:2',
            'total_5' => 'decimal:2',
            'total_10' => 'decimal:2',
            'iva_5' => 'decimal:2',
            'iva_10' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    /**
     * Una factura emitida es un documento fiscal: solo puede anularse.
     */
    protected static function booted(): void
    {
        static::updating(function (Invoice $invoice) {
            $original = InvoiceStatus::from($invoice->getRawOriginal('status'));

            if ($original === InvoiceStatus::DRAFT) {
                return;
            }

            $changed = array_diff(array_keys($invoice->getDirty()), self::CANCELLATION_FIELDS);

            if ($original === InvoiceStatus::CANCELLED || $changed !== []) {
                throw new InvoiceException(
                    'La factura emitida no puede modificarse; solo puede anularse.',
                    409,
                    'INVOICE_NOT_EDITABLE'
                );
            }
        });

        static::deleting(function (Invoice $invoice) {
            if ($invoice->status !== InvoiceStatus::DRAFT) {
                throw new InvoiceException(
                    'Solo puede eliminarse una factura en borrador.',
                    409,
                    'INVOICE_NOT_EDITABLE'
                );
            }
        });
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereIn('status', InvoiceStatus::currentStatuses());
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class)->withTrashed();
    }

    /**
     * Versión del reparto que factura (M9); nula en el flujo particular.
     */
    public function allocation(): BelongsTo
    {
        return $this->belongsTo(WorkOrderAllocation::class, 'allocation_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function stamp(): BelongsTo
    {
        return $this->belongsTo(InvoiceStamp::class, 'invoice_stamp_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    /**
     * Datos de contacto del cliente que la factura no tiene (V10): no bloquean la
     * emisión, la API los informa para que el frontend avise. El RUC o CI no entra:
     * su falta bloquea la emisión (INVOICE_CUSTOMER_TAX_ID_REQUIRED).
     *
     * @return list<string>
     */
    public function missingCustomerData(): array
    {
        return array_values(array_filter(
            ['address', 'phone', 'email'],
            fn (string $field) => blank($this->{'customer_'.$field})
        ));
    }

    /**
     * Plazo de anulación (V19): una factura emitida se anula solo en el mes de su emisión, antes de declararla. Después
     * corresponde una nota de crédito. El mes es el de la zona de la aplicación (APP_TIMEZONE).
     */
    public function isWithinCancellationPeriod(): bool
    {
        return $this->issue_date !== null && $this->issue_date->isSameMonth(now());
    }

    /**
     * Total cobrado (pagos no anulados). Usa paid_total si vino de withSum
     * o la relación si está cargada.
     */
    public function paidTotal(): string
    {
        if (array_key_exists('paid_total', $this->attributes)) {
            return bcadd((string) ($this->attributes['paid_total'] ?? '0'), '0', 2);
        }

        $payments = $this->relationLoaded('payments')
            ? $this->payments->where('status', PaymentStatus::REGISTERED)
            : $this->payments()->registered()->get();

        return $payments->reduce(fn (string $sum, Payment $p) => bcadd($sum, $p->amount, 2), '0.00');
    }

    /**
     * Notas de crédito registradas sobre la factura (P10), también las anuladas.
     */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(InvoiceCreditNote::class)->orderBy('id');
    }

    /**
     * Total acreditado (notas de crédito vigentes). Usa credited_total si vino de
     * withSum o la relación si está cargada.
     */
    public function creditedTotal(): string
    {
        if (array_key_exists('credited_total', $this->attributes)) {
            return bcadd((string) ($this->attributes['credited_total'] ?? '0'), '0', 2);
        }

        $creditNotes = $this->relationLoaded('creditNotes')
            ? $this->creditNotes->where('status', CreditNoteStatus::REGISTERED)
            : $this->creditNotes()->registered()->get();

        return $creditNotes->reduce(fn (string $sum, InvoiceCreditNote $note) => bcadd($sum, $note->total, 2), '0.00');
    }

    /**
     * Retenciones de IVA o renta registradas sobre la factura (M12), también las anuladas.
     */
    public function withholdings(): HasMany
    {
        return $this->hasMany(InvoiceWithholding::class)->orderBy('id');
    }

    /**
     * Total retenido (retenciones vigentes, M12). Usa withheld_total si vino de
     * withSum o la relación si está cargada.
     */
    public function withheldTotal(): string
    {
        if (array_key_exists('withheld_total', $this->attributes)) {
            return bcadd((string) ($this->attributes['withheld_total'] ?? '0'), '0', 2);
        }

        $withholdings = $this->relationLoaded('withholdings')
            ? $this->withholdings->where('status', WithholdingStatus::REGISTERED)
            : $this->withholdings()->registered()->get();

        return $withholdings->reduce(fn (string $sum, InvoiceWithholding $w) => bcadd($sum, $w->amount, 2), '0.00');
    }

    /**
     * Saldo: total menos lo cobrado, lo acreditado (P10) y lo retenido (M12).
     */
    public function balance(): string
    {
        return bcsub(bcsub(bcsub((string) $this->total, $this->paidTotal(), 2), $this->creditedTotal(), 2), $this->withheldTotal(), 2);
    }

    /**
     * Estado de cobro: solo aplica a facturas emitidas. Saldada solo con notas de
     * crédito, sin pagos ni retenciones: acreditada (P10). Una retención cancela
     * parte del saldo como un pago (M12).
     */
    public function paymentStatus(): ?InvoicePaymentStatus
    {
        if ($this->status !== InvoiceStatus::ISSUED) {
            return null;
        }

        $collected = bcadd($this->paidTotal(), $this->withheldTotal(), 2);

        return match (true) {
            bccomp($this->balance(), '0', 2) <= 0 && bccomp($collected, '0', 2) === 0 && bccomp($this->creditedTotal(), '0', 2) > 0 => InvoicePaymentStatus::CREDITED,
            bccomp($this->balance(), '0', 2) <= 0 => InvoicePaymentStatus::PAID,
            bccomp($collected, '0', 2) > 0 => InvoicePaymentStatus::PARTIAL,
            default => InvoicePaymentStatus::UNPAID,
        };
    }

    /**
     * Retención de IVA sugerida (M12): el porcentaje configurado del IVA de la
     * factura menos lo ya retenido de IVA, sin superar el saldo. Solo para una
     * factura emitida a crédito; el cajero carga el importe del comprobante.
     */
    public function vatWithholdingSuggestion(): ?string
    {
        if ($this->status !== InvoiceStatus::ISSUED || $this->condition !== InvoiceCondition::CREDIT) {
            return null;
        }

        $percentage = (string) config('invoice.vat_withholding_percentage', 30);
        $vat = bcadd((string) $this->iva_5, (string) $this->iva_10, 2);
        $suggested = Decimal::round(bcdiv(bcmul($vat, $percentage, 8), '100', 8), (int) config('invoice.decimals', 0));

        $withheld = $this->relationLoaded('withholdings')
            ? $this->withholdings->where('status', WithholdingStatus::REGISTERED)->where('tax', WithholdingTax::VAT)
            : $this->withholdings()->registered()->where('tax', WithholdingTax::VAT)->get();
        $pending = bcsub($suggested, $withheld->reduce(fn (string $sum, InvoiceWithholding $w) => bcadd($sum, $w->amount, 2), '0.00'), 2);
        $balance = $this->balance();
        $amount = bccomp($pending, $balance, 2) > 0 ? $balance : $pending;

        return bccomp($amount, '0', 2) > 0 ? Decimal::of($amount, 2) : '0.00';
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
