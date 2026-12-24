<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\ClientCreditStatus;
use App\Enums\CreditNoteStatus;
use App\Enums\InvoiceCondition;
use App\Enums\InvoiceKind;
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

    /**
     * Los documentos que forman balance(): relación => [columna, nombre de la suma, signo en el saldo]. Un documento nuevo
     * en la fórmula se agrega también acá (lo comprueba OutstandingInvoicesTest).
     */
    private const BALANCE_DOCUMENTS = [
        'payments' => ['amount', 'paid_total', '-'],
        'creditNotes' => ['total', 'credited_total', '-'],
        'withholdings' => ['amount', 'withheld_total', '-'],
        'creditApplications' => ['amount', 'applied_credit_total', '-'],
        'generatedCredits' => ['amount', 'generated_credit_total', '+'],
    ];

    protected $attributes = [
        'kind' => 'standard',
    ];

    protected $fillable = [
        'work_order_id',
        'allocation_id',
        'kind',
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
            'kind' => InvoiceKind::class,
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

    /**
     * La factura de la OT o del reparto: sin las de anticipo (COB-08, regla 18).
     */
    public function scopeStandard(Builder $query): Builder
    {
        return $query->where('kind', InvoiceKind::STANDARD->value);
    }

    public function scopeAdvance(Builder $query): Builder
    {
        return $query->where('kind', InvoiceKind::ADVANCE->value);
    }

    public function isAdvance(): bool
    {
        return $this->kind === InvoiceKind::ADVANCE;
    }

    /**
     * En la factura de anticipo: las líneas de descuento que la descuentan en una factura final (regla 19). La vigente,
     * con `deductingItems()->whereHas('invoice', current)`.
     */
    public function deductingItems(): HasMany
    {
        return $this->hasMany(InvoiceItem::class, 'advance_invoice_id');
    }

    /**
     * La factura final vigente (borrador o emitida) que descuenta este anticipo, si la hay. Con lectura bloqueante: se
     * usa como guarda dentro de una transacción que ya bloqueó la factura de anticipo (regla 21).
     */
    public function deductingInvoice(bool $lock = false): ?Invoice
    {
        // Dos consultas: en MySQL el bloqueo de la consulta exterior no alcanza a una subconsulta, que leería la foto de
        // la transacción y no vería una factura final recién confirmada.
        $items = InvoiceItem::where('advance_invoice_id', $this->id);
        $ids = ($lock ? $items->sharedLock() : $items)->pluck('invoice_id');

        if ($ids->isEmpty()) {
            return null;
        }

        $query = Invoice::current()->whereKey($ids)->orderBy('id');

        return ($lock ? $query->sharedLock() : $query)->first();
    }

    /**
     * Lo que se descuenta de un anticipo emitido en la factura final: su total menos sus notas de crédito (regla 19).
     * Las notas se leen con lectura bloqueante: en MySQL (REPEATABLE READ) una lectura común podría no ver la nota que
     * otro proceso registró mientras se esperaba el bloqueo del anticipo.
     */
    public function advanceDeductibleAmount(): string
    {
        $credited = $this->creditNotes()->registered()->sharedLock()->get()
            ->reduce(fn (string $sum, InvoiceCreditNote $note) => bcadd($sum, $note->total, 2), '0.00');

        return bcsub(Decimal::of($this->total, 2), $credited, 2);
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
     * Aplicaciones de saldos a favor recibidas (COB-07), también las anuladas.
     */
    public function creditApplications(): HasMany
    {
        return $this->hasMany(ClientCreditApplication::class)->orderBy('id');
    }

    /**
     * Total aplicado de saldos a favor (aplicaciones vigentes, COB-07). Usa applied_credit_total si vino de withSum o
     * la relación si está cargada.
     */
    public function appliedCreditTotal(): string
    {
        if (array_key_exists('applied_credit_total', $this->attributes)) {
            return bcadd((string) ($this->attributes['applied_credit_total'] ?? '0'), '0', 2);
        }

        $applications = $this->relationLoaded('creditApplications')
            ? $this->creditApplications->where('status', PaymentStatus::REGISTERED)
            : $this->creditApplications()->registered()->get();

        return $applications->reduce(fn (string $sum, ClientCreditApplication $a) => bcadd($sum, (string) $a->amount, 2), '0.00');
    }

    /**
     * Saldos a favor nacidos de una nota de crédito de esta factura que superó su saldo (COB-09), también los anulados.
     */
    public function generatedCredits(): HasMany
    {
        return $this->hasMany(ClientCredit::class, 'source_invoice_id')->orderBy('id');
    }

    /**
     * Total pasado a saldo a favor (vigentes, COB-09). Usa generated_credit_total si vino de withSum o la relación si
     * está cargada.
     */
    public function generatedCreditTotal(): string
    {
        if (array_key_exists('generated_credit_total', $this->attributes)) {
            return bcadd((string) ($this->attributes['generated_credit_total'] ?? '0'), '0', 2);
        }

        $credits = $this->relationLoaded('generatedCredits')
            ? $this->generatedCredits->where('status', ClientCreditStatus::REGISTERED)
            : $this->generatedCredits()->registered()->get();

        return $credits->reduce(fn (string $sum, ClientCredit $c) => bcadd($sum, (string) $c->amount, 2), '0.00');
    }

    /**
     * Saldo: total menos lo cobrado, lo acreditado (P10), lo retenido (M12) y lo aplicado de saldos a favor (COB-07),
     * más lo que una nota de crédito pasó a saldo a favor (COB-09): así la factura de origen no queda negativa.
     */
    public function balance(): string
    {
        $balance = bcsub(bcsub(bcsub((string) $this->total, $this->paidTotal(), 2), $this->creditedTotal(), 2), $this->withheldTotal(), 2);

        return bcadd(bcsub($balance, $this->appliedCreditTotal(), 2), $this->generatedCreditTotal(), 2);
    }

    /**
     * Las sumas que usa balance(), para precargar en una consulta de facturas (withSum): sin ellas, cada factura
     * consulta sus documentos.
     */
    public static function balanceSums(Builder $query): Builder
    {
        foreach (self::BALANCE_DOCUMENTS as $relation => [$column, $alias]) {
            $query->withSum(["{$relation} as {$alias}" => fn ($q) => $q->registered()], $column);
        }

        return $query;
    }

    /**
     * Facturas emitidas con saldo, de todos los clientes o de uno (R-5, docs/diseno-r5.md). El SQL solo elige cuáles traer:
     * el importe lo da balance(), con las sumas que ya vienen calculadas. Las sumas van agrupadas por factura y no como
     * subconsulta de cada fila, que con decenas de miles de facturas tarda más del doble.
     *
     * @param  list<string>  $columns  Las de la factura; balance() necesita `total`
     */
    public function scopeOutstanding(Builder $query, ?int $clientId = null, array $columns = ['*']): Builder
    {
        $query->select(array_map(fn (string $column) => "invoices.{$column}", $columns))
            ->where('invoices.status', InvoiceStatus::ISSUED)
            ->when($clientId, fn (Builder $q) => $q->where('invoices.client_id', $clientId));
        $balance = 'invoices.total';

        foreach (self::BALANCE_DOCUMENTS as $relation => [$column, $alias, $sign]) {
            $documents = $this->{$relation}();
            $key = $documents->getForeignKeyName();
            $sums = $documents->getRelated()->newQuery()
                ->registered()
                ->whereNotNull($key)
                ->when($clientId, fn (Builder $q) => $q->whereIn($key, self::query()->select('id')->where('client_id', $clientId)))
                ->selectRaw("{$key} as {$alias}_invoice, SUM({$column}) as {$alias}_sum")
                ->groupBy($key);

            $query->leftJoinSub($sums, "{$alias}_documents", "{$alias}_invoice", '=', 'invoices.id')
                ->selectRaw("COALESCE({$alias}_sum, 0) as {$alias}");
            $balance .= " {$sign} COALESCE({$alias}_sum, 0)";
        }

        // Redondeado: SQLite suma los decimales en punto flotante.
        return $query->whereRaw("ROUND({$balance}, 2) > 0");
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

        // La aplicación de un saldo a favor cuenta como cobrada (COB-07, regla 3).
        $collected = bcadd(bcadd($this->paidTotal(), $this->withheldTotal(), 2), $this->appliedCreditTotal(), 2);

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
