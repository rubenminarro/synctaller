<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\CreditNoteReasonCode;
use App\Enums\CreditNoteStatus;
use App\Exceptions\InvoiceException;
use App\Traits\Auditable;
use App\Traits\HasPendingApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Nota de crédito emitida fuera del sistema y registrada sobre una factura
 * emitida (P10). No se edita ni se elimina: un registro mal cargado se anula.
 * La verificación (FAC-03) se fija una sola vez.
 */
class InvoiceCreditNote extends Model
{
    use Auditable, HasPendingApproval;

    private const CANCELLATION_FIELDS = ['status', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'cancellation_reason_code', 'updated_at'];

    private const VERIFICATION_FIELDS = ['verified_by', 'verified_at', 'updated_at'];

    protected $fillable = [
        'invoice_id',
        'number',
        'stamp_number',
        'issue_date',
        'reason',
        'reason_code',
        'issuer_snapshot',
        'status',
        'total',
        'total_exempt',
        'total_5',
        'total_10',
        'iva_5',
        'iva_10',
        'registered_by',
        'verified_by',
        'verified_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'cancellation_reason_code',
    ];

    protected function casts(): array
    {
        return [
            'status' => CreditNoteStatus::class,
            'issue_date' => 'date',
            'reason_code' => CreditNoteReasonCode::class,
            'verified_at' => 'datetime',
            'issuer_snapshot' => 'array',
            'total' => 'decimal:2',
            'total_exempt' => 'decimal:2',
            'total_5' => 'decimal:2',
            'total_10' => 'decimal:2',
            'iva_5' => 'decimal:2',
            'iva_10' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $creditNote) {
            $original = CreditNoteStatus::from($creditNote->getRawOriginal('status'));
            // La verificación se fija una vez: una nota verificada no vuelve a cambiar esos campos.
            $allowed = $creditNote->getRawOriginal('verified_at') === null
                ? [...self::CANCELLATION_FIELDS, ...self::VERIFICATION_FIELDS]
                : self::CANCELLATION_FIELDS;
            $changed = array_diff(array_keys($creditNote->getDirty()), $allowed);

            if ($original === CreditNoteStatus::CANCELLED || $changed !== []) {
                self::immutable();
            }
        });

        static::deleting(fn () => self::immutable());
    }

    public static function immutable(): never
    {
        throw new InvoiceException(
            'Una nota de crédito registrada no se modifica ni se elimina; solo puede anularse.',
            409,
            'CREDIT_NOTE_IMMUTABLE'
        );
    }

    public function scopeRegistered(Builder $query): Builder
    {
        return $query->where('status', CreditNoteStatus::REGISTERED);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceCreditNoteItem::class)->orderBy('id');
    }

    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by')->withTrashed();
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by')->withTrashed();
    }

    /**
     * Adjuntos vigentes (FAC-03); los dados de baja quedan fuera por la baja lógica.
     */
    public function documents(): HasMany
    {
        return $this->hasMany(CreditNoteDocument::class)->orderBy('id');
    }

    /**
     * El saldo a favor que nació de la nota porque superó el saldo de la factura (COB-09), o null.
     */
    public function clientCredit(): HasOne
    {
        return $this->hasOne(ClientCredit::class)->latestOfMany();
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by')->withTrashed();
    }
}
