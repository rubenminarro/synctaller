<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\ClientCreditOrigin;
use App\Enums\ClientCreditState;
use App\Enums\ClientCreditStatus;
use App\Enums\ClientRefundStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\ClientCreditException;
use App\Traits\Auditable;
use App\Traits\HasPendingApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Saldo a favor de un cliente (COB-07, reglas de negocio 6.53, docs/diseno-cob-saldos.md): dinero ya cobrado que el
 * taller le debe. Nace de una nota de crédito que supera el saldo de su factura (COB-09) o del remanente de un lote de
 * pago (C4-D05), nunca a mano. Se aplica a facturas del mismo cliente o se devuelve; no vence solo. No se edita: solo
 * cambia con la baja administrativa del disponible (regla 15) o la anulación junto con su origen (regla 13).
 */
class ClientCredit extends Model
{
    use Auditable, HasPendingApproval;

    private const MUTABLE_FIELDS = [
        'status', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'cancellation_reason_code',
        'written_off_amount', 'written_off_at', 'written_off_by', 'written_off_reason', 'updated_at',
    ];

    protected $fillable = [
        'code',
        'client_id',
        'origin',
        'invoice_credit_note_id',
        'source_invoice_id',
        'payment_batch_id',
        'work_order_id',
        'credit_date',
        'amount',
        'written_off_amount',
        'written_off_at',
        'written_off_by',
        'written_off_reason',
        'status',
        'created_by',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'cancellation_reason_code',
    ];

    protected function casts(): array
    {
        return [
            'origin' => ClientCreditOrigin::class,
            'status' => ClientCreditStatus::class,
            'credit_date' => 'date',
            'amount' => 'decimal:2',
            'written_off_amount' => 'decimal:2',
            'written_off_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $credit) {
            $original = ClientCreditStatus::from($credit->getRawOriginal('status'));
            $changed = array_diff(array_keys($credit->getDirty()), self::MUTABLE_FIELDS);

            if ($original === ClientCreditStatus::CANCELLED || $changed !== []) {
                self::immutable();
            }
        });

        static::deleting(fn () => self::immutable());
    }

    public static function immutable(): never
    {
        throw new ClientCreditException(
            'Un saldo a favor no se modifica ni se elimina: se aplica, se devuelve o se da de baja.',
            409,
            'CLIENT_CREDIT_NOT_EDITABLE'
        );
    }

    public function scopeRegistered(Builder $query): Builder
    {
        return $query->where('status', ClientCreditStatus::REGISTERED);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(InvoiceCreditNote::class, 'invoice_credit_note_id');
    }

    public function sourceInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'source_invoice_id');
    }

    public function paymentBatch(): BelongsTo
    {
        return $this->belongsTo(PaymentBatch::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    /**
     * Aplicaciones a facturas, también las anuladas.
     */
    public function applications(): HasMany
    {
        return $this->hasMany(ClientCreditApplication::class)->orderBy('id');
    }

    /**
     * Devoluciones, también las anuladas y las no aprobadas.
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(ClientRefund::class)->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function writer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'written_off_by');
    }

    /**
     * Lo aplicado a facturas (aplicaciones vigentes). Usa `applied_total` si vino de `withSum`.
     */
    public function appliedTotal(): string
    {
        if (array_key_exists('applied_total', $this->attributes)) {
            return bcadd((string) ($this->attributes['applied_total'] ?? '0'), '0', 2);
        }

        $applications = $this->relationLoaded('applications')
            ? $this->applications->where('status', PaymentStatus::REGISTERED)
            : $this->applications()->where('status', PaymentStatus::REGISTERED)->get();

        return $applications->reduce(fn (string $sum, ClientCreditApplication $a) => bcadd($sum, (string) $a->amount, 2), '0.00');
    }

    /**
     * Lo devuelto: las devoluciones registradas y las que esperan su aprobación, que reservan el importe. Usa
     * `refunded_total` si vino de `withSum`.
     */
    public function refundedTotal(): string
    {
        if (array_key_exists('refunded_total', $this->attributes)) {
            return bcadd((string) ($this->attributes['refunded_total'] ?? '0'), '0', 2);
        }

        $refunds = $this->relationLoaded('refunds')
            ? $this->refunds->filter(fn (ClientRefund $refund) => $refund->status->holdsCredit())
            : $this->refunds()->whereIn('status', ClientRefundStatus::holding())->get();

        return $refunds->reduce(fn (string $sum, ClientRefund $r) => bcadd($sum, (string) $r->amount, 2), '0.00');
    }

    /**
     * Disponible (regla 5): importe − aplicado − devuelto − dado de baja. Cero si se anuló.
     */
    public function available(): string
    {
        if ($this->status === ClientCreditStatus::CANCELLED) {
            return '0.00';
        }

        $used = bcadd(bcadd($this->appliedTotal(), $this->refundedTotal(), 2), (string) $this->written_off_amount, 2);

        return bcsub((string) $this->amount, $used, 2);
    }

    /**
     * ¿Tiene uso? Una aplicación o una devolución vigente, o una baja: su origen ya no se anula (regla 13).
     */
    public function isUsed(): bool
    {
        return bccomp($this->appliedTotal(), '0', 2) > 0
            || bccomp($this->refundedTotal(), '0', 2) > 0
            || bccomp((string) $this->written_off_amount, '0', 2) > 0;
    }

    public function state(): ClientCreditState
    {
        return match (true) {
            $this->status === ClientCreditStatus::CANCELLED => ClientCreditState::CANCELLED,
            bccomp($this->available(), '0', 2) > 0 => ClientCreditState::AVAILABLE,
            default => ClientCreditState::USED,
        };
    }

    public function auditContext(): array
    {
        return ['code' => $this->code, 'client_id' => $this->client_id];
    }
}
