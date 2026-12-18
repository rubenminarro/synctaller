<?php

namespace App\Http\Resources;

use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * Cobro pendiente de acreditar (CON-02a, regla 2): el cobro con su factura y los días que lleva esperando.
 *
 * @mixin Payment
 */
class PendingSettlementPaymentResource extends PaymentResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'bank' => $this->bank,
            'pending_days' => (int) $this->payment_date->copy()->startOfDay()->diffInDays(today()),
        ];
    }
}
