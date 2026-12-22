<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Models\ClientRefund;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Devolución de dinero de un saldo a favor (COB-07, reglas 9 a 12), con quién la autorizó y quién la ejecutó (C2-D04).
 *
 * @mixin ClientRefund
 */
class ClientRefundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'client_credit' => $this->relationLoaded('credit') && $this->credit !== null
                ? ['id' => $this->credit->id, 'code' => $this->credit->code]
                : ['id' => $this->client_credit_id, 'code' => null],
            'refund_date' => $this->refund_date?->toDateString(),
            'amount' => $this->amount,
            'method' => ['value' => $this->method->value, 'label' => $this->method->label()],
            'bank_account' => $this->bankAccount === null ? null : [
                'id' => $this->bankAccount->id,
                'name' => $this->bankAccount->name,
                'bank_name' => $this->bankAccount->bank_name,
                'account_number' => $this->bankAccount->account_number,
            ],
            'reference' => $this->reference,
            'reason' => $this->reason,
            'status' => $this->status->present(),
            'cash_session' => CashSessionResource::brief($this->cashSession),
            'cancel_cash_session' => CashSessionResource::brief($this->cancelCashSession),
            'approved_by' => self::user($this->approver),
            'rejection_reason' => $this->rejection_reason,
            // SEG-04: la solicitud pendiente de aprobación, o null.
            'pending_approval' => OperationApprovalResource::pending($this->pendingApproval),
            'created_by' => self::user($this->creator),
            'created_at' => $this->created_at,
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => self::user($this->canceller),
            'cancellation_reason' => $this->cancellation_reason,
            'cancellation_reason_code' => CancellationReasonCode::present($this->cancellation_reason_code),
        ];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private static function user(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => trim("{$user->first_name} {$user->last_name}")];
    }
}
