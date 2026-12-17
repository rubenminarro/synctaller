<?php

namespace App\Http\Requests;

/**
 * Anulación de un cobro o de un pago a proveedor: motivo obligatorio, como la factura, más la caja de la
 * contrapartida cuando la sesión del pago ya cerró (COB-03, regla 14).
 */
class CancelCashPaymentRequest extends CancelInvoiceRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'cash_session_id' => CashSessionField::RULES,
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            ...CashSessionField::MESSAGES,
        ];
    }

    public function cashSessionId(): ?int
    {
        return $this->filled('cash_session_id') ? (int) $this->input('cash_session_id') : null;
    }
}
