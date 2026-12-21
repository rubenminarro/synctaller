<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Models\CardSettlement;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Liquidación de tarjeta, para el listado (CON-02b, reglas 6.49). Los totales los calcula el backend (regla 10). El
 * detalle, con las líneas y los adjuntos, es `ShowCardSettlementResource`.
 *
 * @mixin CardSettlement
 */
class CardSettlementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->present(),
            'processor' => $this->processor === null ? null : [
                'id' => $this->processor->id,
                'name' => $this->processor->name,
                'tax_id' => $this->processor->tax_id,
            ],
            'bank_account' => $this->bankAccount === null ? null : [
                'id' => $this->bankAccount->id,
                'name' => $this->bankAccount->name,
                'bank_name' => $this->bankAccount->bank_name,
                'account_number' => $this->bankAccount->account_number,
            ],
            'document_number' => $this->document_number,
            'stamp_number' => $this->stamp_number,
            'document_date' => $this->document_date?->toDateString(),
            'credited_on' => $this->credited_on?->toDateString(),
            'gross_amount' => $this->gross_amount,
            'commission_amount' => $this->commission_amount,
            'commission_vat_amount' => $this->commission_vat_amount,
            'vat_withholding_amount' => $this->vat_withholding_amount,
            'income_withholding_amount' => $this->income_withholding_amount,
            'expected_net_amount' => $this->expected_net_amount,
            'credited_amount' => $this->credited_amount,
            'difference_amount' => $this->difference_amount,
            'difference_reason' => $this->difference_reason,
            'notes' => $this->notes,
            'lines_count' => $this->lines_count ?? ($this->relationLoaded('lines') ? $this->lines->count() : $this->lines()->count()),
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
     * @return array{id: int, name: string}|null
     */
    protected static function user(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => "{$user->first_name} {$user->last_name}"];
    }
}
