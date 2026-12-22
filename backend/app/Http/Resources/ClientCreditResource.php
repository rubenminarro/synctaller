<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Models\ClientCredit;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Saldo a favor, para el listado (COB-07, reglas 6.53). El detalle, con su origen, aplicaciones y devoluciones, es
 * `ShowClientCreditResource`. El disponible y su antigüedad los calcula la API.
 *
 * @mixin ClientCredit
 */
class ClientCreditResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $available = $this->available();

        return [
            'id' => $this->id,
            'code' => $this->code,
            'client' => $this->client === null ? null : [
                'id' => $this->client->id,
                'display_name' => $this->client->display_name,
                'document_number' => $this->client->document_number,
            ],
            'origin' => $this->origin->present(),
            'origin_document' => $this->originDocument(),
            'credit_date' => $this->credit_date?->toDateString(),
            'amount' => $this->amount,
            'applied_total' => $this->appliedTotal(),
            'refunded_total' => $this->refundedTotal(),
            'written_off_amount' => $this->written_off_amount,
            'available' => $available,
            'state' => $this->state()->present(),
            // Regla 16: la antigüedad de lo disponible, en días desde la fecha del saldo.
            'age_days' => bccomp($available, '0', 2) > 0 ? (int) $this->credit_date->copy()->startOfDay()->diffInDays(today()) : null,
            'work_order_id' => $this->work_order_id,
            'written_off_at' => $this->written_off_at,
            'written_off_by' => self::user($this->writer),
            'written_off_reason' => $this->written_off_reason,
            // SEG-04: la baja pendiente de aprobación, o null.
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
     * Resumen para la clave `client_credit` de la nota de crédito y del lote: el saldo a favor, o `null`.
     *
     * @return array{id: int, code: string, amount: mixed, available: string, state: array{value: string, label: string}}|null
     */
    public static function brief(?ClientCredit $credit): ?array
    {
        return $credit === null ? null : [
            'id' => $credit->id,
            'code' => $credit->code,
            'amount' => $credit->amount,
            'available' => $credit->available(),
            'state' => $credit->state()->present(),
        ];
    }

    /**
     * El documento de origen, para el enlace: la nota de crédito (con su factura) o el lote.
     *
     * @return array<string, mixed>|null
     */
    private function originDocument(): ?array
    {
        if ($this->payment_batch_id !== null) {
            return ['type' => 'payment_batch', 'id' => $this->payment_batch_id, 'number' => $this->paymentBatch?->code, 'invoice_id' => null, 'invoice_number' => null];
        }

        return $this->invoice_credit_note_id === null ? null : [
            'type' => 'credit_note',
            'id' => $this->invoice_credit_note_id,
            'number' => $this->creditNote?->number,
            'invoice_id' => $this->source_invoice_id,
            'invoice_number' => $this->sourceInvoice?->number,
        ];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    protected static function user(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => trim("{$user->first_name} {$user->last_name}")];
    }
}
