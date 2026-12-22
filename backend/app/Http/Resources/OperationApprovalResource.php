<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Models\CardSettlement;
use App\Models\CashSession;
use App\Models\ClientCredit;
use App\Models\ClientRefund;
use App\Models\OperationApproval;
use App\Models\PaymentBatch;
use App\Models\PaymentBatchSettlement;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Solicitud de una operación sensible (SEG-04). El documento va resumido, con la factura a la que pertenece para el
 * enlace del detalle.
 *
 * @mixin OperationApproval
 */
class OperationApprovalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $invoice = $this->invoice();

        return [
            'id' => $this->id,
            'operation' => $this->operation->present(),
            'status' => ['value' => $this->status->value, 'label' => $this->status->label()],
            'document' => [
                'id' => $this->approvable_id,
                'label' => ucfirst($this->documentLabel()),
                'invoice_id' => $invoice?->id,
                'invoice_number' => $invoice?->number,
                'customer_name' => $invoice?->customer_name,
                // COB-04: la sesión de caja del cierre con diferencia, para el enlace del detalle.
                'cash_session_id' => $this->approvable instanceof CashSession ? $this->approvable_id : null,
                // CON-02b: la liquidación de tarjeta con diferencia, para el enlace del detalle.
                'card_settlement_id' => $this->approvable instanceof CardSettlement ? $this->approvable_id : null,
                // CON-03: el lote de pago que se anula, o cuya acreditación tiene diferencia, para el enlace del detalle.
                'payment_batch_id' => match (true) {
                    $this->approvable instanceof PaymentBatch => $this->approvable_id,
                    $this->approvable instanceof PaymentBatchSettlement => $this->approvable->payment_batch_id,
                    default => null,
                },
                // COB-07: el saldo a favor que se da de baja, o el de la devolución, para el enlace del detalle.
                'client_credit_id' => match (true) {
                    $this->approvable instanceof ClientCredit => $this->approvable_id,
                    $this->approvable instanceof ClientRefund => $this->approvable->client_credit_id,
                    default => null,
                },
            ],
            'amount' => $this->amount,
            'document_date' => $this->document_date?->toDateString(),
            'reason' => $this->reason,
            'reason_code' => CancellationReasonCode::present($this->reason_code),
            'requested_by' => self::user($this->requester),
            'requested_at' => $this->requested_at,
            'decided_by' => self::user($this->decider),
            'decided_at' => $this->decided_at,
            'decision_notes' => $this->decision_notes,
        ];
    }

    /**
     * Resumen para la clave `pending_approval` del documento: la solicitud pendiente, o `null`.
     *
     * @return array{id: int, requested_by: array{id: int, name: string}|null, requested_at: mixed}|null
     */
    public static function pending(?OperationApproval $approval): ?array
    {
        return $approval === null ? null : [
            'id' => $approval->id,
            'requested_by' => self::user($approval->requester),
            'requested_at' => $approval->requested_at,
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
