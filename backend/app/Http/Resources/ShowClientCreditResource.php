<?php

namespace App\Http\Resources;

use App\Models\ClientCredit;
use App\Models\ClientCreditApplication;
use App\Models\ClientRefund;
use Illuminate\Http\Request;

/**
 * Detalle de un saldo a favor (COB-07): la cabecera, sus aplicaciones y sus devoluciones, también las anuladas.
 *
 * @mixin ClientCredit
 */
class ShowClientCreditResource extends ClientCreditResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'applications' => $this->applications->map(fn (ClientCreditApplication $application) => (new ClientCreditApplicationResource($application))->resolve($request))->values()->all(),
            'refunds' => $this->refunds->map(fn (ClientRefund $refund) => (new ClientRefundResource($refund))->resolve($request))->values()->all(),
        ];
    }
}
