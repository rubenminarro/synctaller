<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethod;

/**
 * Reportes de la acreditación de los cobros (CON-05): el período de `ReportRequest` (comisiones y diferencias; los
 * pendientes son a hoy) y los filtros de cada reporte. Un filtro que el reporte no usa se ignora.
 */
class SettlementReportRequest extends ReportRequest
{
    /**
     * Medios que se acreditan: el efectivo va a la caja.
     */
    private const METHODS = ['transfer', 'check', 'card'];

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'bank_account_id' => ['nullable', 'integer'],
            'card_processor_id' => ['nullable', 'integer'],
            'method' => ['nullable', 'in:'.implode(',', self::METHODS)],
            'sign' => ['nullable', 'in:positive,negative'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'bank_account_id.integer' => 'La cuenta bancaria no es válida.',
            'card_processor_id.integer' => 'La procesadora no es válida.',
            'method.in' => 'El medio debe ser transfer, check o card.',
            'sign.in' => 'El signo debe ser positive o negative.',
        ];
    }

    public function bankAccountId(): ?int
    {
        return $this->filled('bank_account_id') ? $this->integer('bank_account_id') : null;
    }

    public function cardProcessorId(): ?int
    {
        return $this->filled('card_processor_id') ? $this->integer('card_processor_id') : null;
    }

    /**
     * No se llama `method()`: pisaría el método HTTP del request.
     */
    public function paymentMethod(): ?PaymentMethod
    {
        return $this->filled('method') ? PaymentMethod::from($this->input('method')) : null;
    }
}
