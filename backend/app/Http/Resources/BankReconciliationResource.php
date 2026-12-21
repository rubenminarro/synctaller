<?php

namespace App\Http\Resources;

use App\Enums\CancellationReasonCode;
use App\Models\BankReconciliation;
use App\Models\User;
use App\Services\BankReconciliationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Conciliación bancaria, para el historial (CON-04, reglas 6.51). Los totales los calcula el backend (regla 8): al
 * momento si está abierta, los guardados al cerrar si no. El detalle es `ShowBankReconciliationResource`.
 *
 * @mixin BankReconciliation
 */
class BankReconciliationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->present(),
            'bank_account' => $this->bankAccount === null ? null : [
                'id' => $this->bankAccount->id,
                'name' => $this->bankAccount->name,
                'bank_name' => $this->bankAccount->bank_name,
                'account_number' => $this->bankAccount->account_number,
                'is_active' => $this->bankAccount->is_active,
            ],
            'period_start' => $this->period_start?->toDateString(),
            'period_end' => $this->period_end?->toDateString(),
            'statement_reference' => $this->statement_reference,
            'notes' => $this->notes,
            'totals' => app(BankReconciliationService::class)->totals($this->resource),
            'created_by' => self::user($this->creator),
            'created_at' => $this->created_at,
            'closed_at' => $this->closed_at,
            'closed_by' => self::user($this->closer),
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => self::user($this->canceller),
            'cancellation_reason' => $this->cancellation_reason,
            'cancellation_reason_code' => CancellationReasonCode::present($this->cancellation_reason_code),
        ];
    }

    /**
     * Resumen para la clave `reconciliation` de una acreditación, una liquidación o una acreditación de lote: la
     * conciliación vigente que la marcó, o `null`.
     *
     * @return array{id: int, status: array{value: string, label: string}, period_start: string|null, period_end: string|null, bank_account_name: string|null}|null
     */
    public static function brief(?BankReconciliation $reconciliation): ?array
    {
        return $reconciliation === null ? null : [
            'id' => $reconciliation->id,
            'status' => $reconciliation->status->present(),
            'period_start' => $reconciliation->period_start?->toDateString(),
            'period_end' => $reconciliation->period_end?->toDateString(),
            'bank_account_name' => $reconciliation->bankAccount?->name,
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
