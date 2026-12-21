<?php

namespace App\Http\Resources;

use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\BankReconciliationUnregisteredLine;
use App\Services\BankReconciliationService;
use Illuminate\Http\Request;

/**
 * Detalle de una conciliación (CON-04): la cabecera con sus totales, los movimientos marcados (con su tipo, código y
 * pagador), las partidas del extracto sin registro y los adjuntos.
 *
 * @mixin BankReconciliation
 */
class ShowBankReconciliationResource extends BankReconciliationResource
{
    public function toArray(Request $request): array
    {
        $items = $this->items;
        $described = app(BankReconciliationService::class)->describe(
            $items->map(fn (BankReconciliationItem $item) => ['type' => $item->movementType()->value, 'id' => $item->movementId()])
        );

        return [
            ...parent::toArray($request),
            'items' => $items->map(fn (BankReconciliationItem $item) => [
                'id' => $item->id,
                'movement' => $described[$item->movementType()->key($item->movementId())] ?? null,
                'amount' => $item->amount,
                'credited_on' => $item->credited_on?->toDateString(),
                'statement_date' => $item->statement_date?->toDateString(),
                'is_carried_over' => $item->credited_on !== null && $item->credited_on->lt($this->period_start),
            ])->values()->all(),
            'unregistered_lines' => $this->unregisteredLines->map(fn (BankReconciliationUnregisteredLine $line) => [
                'id' => $line->id,
                'statement_date' => $line->statement_date?->toDateString(),
                'amount' => $line->amount,
                'description' => $line->description,
                'created_by' => self::user($line->creator),
                'created_at' => $line->created_at,
            ])->values()->all(),
            'documents' => BankReconciliationDocumentResource::collection($this->documents)->resolve($request),
        ];
    }
}
