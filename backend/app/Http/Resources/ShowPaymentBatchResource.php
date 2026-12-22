<?php

namespace App\Http\Resources;

use App\Models\InvoiceWithholding;
use App\Models\Payment;
use App\Models\PaymentBatch;
use Illuminate\Http\Request;

/**
 * Detalle de un lote de pago (CON-03): la cabecera, un cobro por factura, las retenciones y la acreditación vigente.
 *
 * @mixin PaymentBatch
 */
class ShowPaymentBatchResource extends PaymentBatchResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'payments' => $this->payments->map(fn (Payment $payment) => [
                'id' => $payment->id,
                'invoice_id' => $payment->invoice_id,
                'invoice_number' => $payment->invoice?->number,
                'receipt_number' => $payment->receipt_number,
                'payment_date' => $payment->payment_date?->toDateString(),
                'amount' => $payment->amount,
                'status' => ['value' => $payment->status->value, 'label' => $payment->status->label()],
                'cash_session' => CashSessionResource::brief($payment->cashSession),
                'cancel_cash_session' => CashSessionResource::brief($payment->cancelCashSession),
            ])->values()->all(),
            'withholdings' => $this->withholdings->map(fn (InvoiceWithholding $withholding) => [
                'id' => $withholding->id,
                'invoice_id' => $withholding->invoice_id,
                'invoice_number' => $withholding->invoice?->number,
                'tax' => ['value' => $withholding->tax->value, 'label' => $withholding->tax->label()],
                'amount' => $withholding->amount,
                'certificate_number' => $withholding->certificate_number,
                'certificate_stamp_number' => $withholding->certificate_stamp_number,
                'withholding_date' => $withholding->withholding_date?->toDateString(),
                'status' => ['value' => $withholding->status->value, 'label' => $withholding->status->label()],
            ])->values()->all(),
            // COB-07: el saldo a favor del remanente, o null.
            'client_credit' => ClientCreditResource::brief($this->clientCredit),
            // La acreditación necesita su lote (`batch_needs_cancel`): es este mismo, sin otra consulta.
            'settlement_detail' => $this->settlement === null ? null
                : (new PaymentBatchSettlementResource($this->settlement->setRelation('batch', $this->resource)))->resolve($request),
        ];
    }
}
