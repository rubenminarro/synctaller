<?php

namespace App\Models;

use App\Enums\CancellationReasonCode;
use App\Enums\ClientRefundStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\ClientCreditException;
use App\Traits\Auditable;
use App\Traits\HasPendingApproval;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Devolución de dinero de un saldo a favor (COB-07, reglas 9 a 12): un egreso real con su medio, que en efectivo sale
 * de una sesión de caja. Puede esperar la aprobación de `client_refund` (SEG-04). Deja un comprobante `DEV-` con quién
 * autorizó y quién ejecutó (C2-D04). No se edita: se anula.
 */
class ClientRefund extends Model
{
    use Auditable, HasPendingApproval;

    private const MUTABLE_FIELDS = [
        'status', 'approved_by', 'rejection_reason', 'cancelled_at', 'cancelled_by', 'cancellation_reason',
        'cancellation_reason_code', 'cancel_cash_session_id', 'updated_at',
    ];

    protected $fillable = [
        'code',
        'client_credit_id',
        'refund_date',
        'amount',
        'method',
        'bank_account_id',
        'reference',
        'reason',
        'cash_session_id',
        'cancel_cash_session_id',
        'status',
        'approved_by',
        'created_by',
        'rejection_reason',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'cancellation_reason_code',
    ];

    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'status' => ClientRefundStatus::class,
            'refund_date' => 'date',
            'amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'cancellation_reason_code' => CancellationReasonCode::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $refund) {
            $original = ClientRefundStatus::from($refund->getRawOriginal('status'));
            $changed = array_diff(array_keys($refund->getDirty()), self::MUTABLE_FIELDS);
            $closed = $original === ClientRefundStatus::CANCELLED || $original === ClientRefundStatus::REJECTED;

            if ($closed || $changed !== []) {
                self::immutable();
            }
        });

        static::deleting(fn () => self::immutable());
    }

    public static function immutable(): never
    {
        throw new ClientCreditException(
            'Una devolución registrada no se modifica ni se elimina: se anula.',
            409,
            'CLIENT_CREDIT_NOT_EDITABLE'
        );
    }

    public function credit(): BelongsTo
    {
        return $this->belongsTo(ClientCredit::class, 'client_credit_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }

    public function cancelCashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class, 'cancel_cash_session_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
