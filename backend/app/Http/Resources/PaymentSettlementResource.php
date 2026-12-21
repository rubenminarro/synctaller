<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Enums\PaymentSettlementStatus;
use App\Enums\PaymentStatus;
use App\Models\PaymentSettlement;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Acreditación de un cobro (CON-02a y CON-02b, reglas 6.49). La diferencia la calcula el backend (regla 5).
 *
 * @mixin PaymentSettlement
 */
class PaymentSettlementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $payment = $this->payment;

        return [
            'id' => $this->id,
            'status' => $this->status->present(),
            'payment' => [
                'id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
                'payment_date' => $payment->payment_date?->toDateString(),
                'amount' => $payment->amount,
                'method' => ['value' => $payment->method->value, 'label' => $payment->method->label()],
                'reference' => $payment->reference,
                'bank' => $payment->bank,
                'status' => ['value' => $payment->status->value, 'label' => $payment->status->label()],
                'invoice_id' => $payment->invoice_id,
                'invoice_number' => $payment->invoice?->number,
                'customer_name' => $payment->invoice?->customer_name,
            ],
            'bank_account' => $this->bankAccount === null ? null : [
                'id' => $this->bankAccount->id,
                'name' => $this->bankAccount->name,
                'bank_name' => $this->bankAccount->bank_name,
                'account_number' => $this->bankAccount->account_number,
            ],
            'credited_on' => $this->credited_on?->toDateString(),
            'credited_amount' => $this->credited_amount,
            'bank_charges' => $this->bank_charges,
            // CON-02b: en una línea de liquidación de tarjeta, su comisión (IVA incluido) y sus retenciones; 0 en el
            // resto. La diferencia de una liquidación queda en su cabecera.
            'commission_amount' => $this->commission_amount,
            'vat_withholding_amount' => $this->vat_withholding_amount,
            'income_withholding_amount' => $this->income_withholding_amount,
            'card_settlement' => $this->cardSettlement === null ? null : [
                'id' => $this->cardSettlement->id,
                'document_number' => $this->cardSettlement->document_number,
                'processor_name' => $this->cardSettlement->processor?->name,
            ],
            // CON-03: en un cobro de un lote, su lote; la acreditación, los gastos y la diferencia están en la del lote.
            'payment_batch' => PaymentBatchResource::brief($payment->payment_batch_id, $payment->payment_batch_id === null ? null : $payment->batch),
            'difference_amount' => $this->difference_amount,
            'difference_reason' => $this->difference_reason,
            'rejection_reason' => $this->rejection_reason,
            'notes' => $this->notes,
            // Rechazada con el cobro todavía registrado: el administrador tiene que anular el cobro (regla 7).
            'payment_needs_cancel' => $this->status === PaymentSettlementStatus::REJECTED && $payment->status === PaymentStatus::REGISTERED,
            // SEG-04: la solicitud de aprobación de la diferencia, mientras espera.
            // CON-04: la conciliación vigente que marcó la acreditación, o null. Mientras esté conciliada no se anula.
            'reconciliation' => BankReconciliationResource::brief($this->reconciliationItem?->reconciliation),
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
     * Resumen para la clave `settlement` del cobro: la acreditación vigente, o `null` si está pendiente (o no se
     * acredita: efectivo).
     *
     * @return array{id: int, status: array{value: string, label: string}, credited_on: string|null, bank_account_name: string|null}|null
     */
    public static function brief(?PaymentSettlement $settlement): ?array
    {
        return $settlement === null ? null : [
            'id' => $settlement->id,
            'status' => $settlement->status->present(),
            'credited_on' => $settlement->credited_on?->toDateString(),
            'bank_account_name' => $settlement->bankAccount?->name,
        ];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private static function user(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => "{$user->first_name} {$user->last_name}"];
    }
}
