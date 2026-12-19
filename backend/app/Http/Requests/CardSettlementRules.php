<?php

namespace App\Http\Requests;

/**
 * Reglas y mensajes de una liquidación de tarjeta (CON-02b, reglas 9 y 10 del diseño de CON-02), compartidos por el
 * registro y la vista previa (P-7). En la vista previa la cabecera es opcional: alcanzan las líneas para calcular los
 * totales. Los importes son guaraníes enteros. Que la comisión y las retenciones no superen el cobro, y el IVA de la
 * comisión no supere la comisión total (Q-4), lo comprueba el servicio, que conoce el importe de cada cobro.
 */
final class CardSettlementRules
{
    public const MAX_LINES = 200;

    private const AMOUNT = ['integer', 'min:0', 'max:999999999999'];

    public static function rules(bool $preview): array
    {
        $header = $preview ? ['nullable'] : ['required'];

        return [
            'card_processor_id' => [...$header, 'integer', 'exists:card_processors,id'],
            'bank_account_id' => [...$header, 'integer', 'exists:bank_accounts,id'],
            'document_number' => [...$header, 'string', 'max:20', 'regex:/^[\pN\-]+$/u'],
            'stamp_number' => [...$header, 'string', 'max:30', 'regex:/^[\pN\-]+$/u'],
            'document_date' => [...$header, 'date_format:Y-m-d', 'before_or_equal:today'],
            'credited_on' => [...$header, 'date_format:Y-m-d', 'before_or_equal:today'],
            'commission_vat_amount' => ['nullable', ...self::AMOUNT],
            'credited_amount' => [...$header, 'integer', 'min:1', 'max:999999999999'],
            'difference_reason' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*' => ['array:payment_id,commission_amount,vat_withholding_amount,income_withholding_amount'],
            'lines.*.payment_id' => ['required', 'integer', 'distinct'],
            'lines.*.commission_amount' => ['required', ...self::AMOUNT],
            'lines.*.vat_withholding_amount' => ['nullable', ...self::AMOUNT],
            'lines.*.income_withholding_amount' => ['nullable', ...self::AMOUNT],
        ];
    }

    public const MESSAGES = [
        'card_processor_id.required' => 'La procesadora es obligatoria.',
        'card_processor_id.integer' => 'La procesadora no es válida.',
        'card_processor_id.exists' => 'La procesadora no existe.',
        'bank_account_id.required' => 'La cuenta del taller es obligatoria.',
        'bank_account_id.integer' => 'La cuenta del taller no es válida.',
        'bank_account_id.exists' => 'La cuenta del taller no existe.',
        'document_number.required' => 'El número de la factura-liquidación es obligatorio.',
        'document_number.string' => 'El número de la factura-liquidación debe ser texto.',
        'document_number.max' => 'El número de la factura-liquidación no puede superar los 20 caracteres.',
        'document_number.regex' => 'El número de la factura-liquidación solo admite números y guiones.',
        'stamp_number.required' => 'El timbrado es obligatorio.',
        'stamp_number.string' => 'El timbrado debe ser texto.',
        'stamp_number.max' => 'El timbrado no puede superar los 30 caracteres.',
        'stamp_number.regex' => 'El timbrado solo admite números y guiones.',
        'document_date.required' => 'La fecha de la factura-liquidación es obligatoria.',
        'document_date.date_format' => 'La fecha de la factura-liquidación debe tener el formato AAAA-MM-DD.',
        'document_date.before_or_equal' => 'La fecha de la factura-liquidación no puede ser futura.',
        'credited_on.required' => 'La fecha de acreditación es obligatoria.',
        'credited_on.date_format' => 'La fecha de acreditación debe tener el formato AAAA-MM-DD.',
        'credited_on.before_or_equal' => 'La fecha de acreditación no puede ser futura.',
        'commission_vat_amount.integer' => 'El IVA de la comisión debe ser un número entero, sin decimales.',
        'commission_vat_amount.min' => 'El IVA de la comisión no puede ser negativo.',
        'commission_vat_amount.max' => 'El IVA de la comisión es demasiado grande.',
        'credited_amount.required' => 'El importe acreditado es obligatorio.',
        'credited_amount.integer' => 'El importe acreditado debe ser un número entero, sin decimales.',
        'credited_amount.min' => 'El importe acreditado debe ser mayor que cero.',
        'credited_amount.max' => 'El importe acreditado es demasiado grande.',
        'difference_reason.string' => 'El motivo de la diferencia debe ser texto.',
        'difference_reason.max' => 'El motivo de la diferencia no debe superar los 1000 caracteres.',
        'notes.string' => 'Las notas deben ser texto.',
        'notes.max' => 'Las notas no deben superar los 1000 caracteres.',
        'lines.required' => 'Elija al menos un cobro con tarjeta.',
        'lines.array' => 'Los cobros de la liquidación no son válidos.',
        'lines.min' => 'Elija al menos un cobro con tarjeta.',
        'lines.max' => 'Una liquidación no puede tener más de '.self::MAX_LINES.' cobros.',
        'lines.*.array' => 'La línea de la liquidación no es válida.',
        'lines.*.payment_id.required' => 'Falta el cobro de la línea.',
        'lines.*.payment_id.integer' => 'El cobro de la línea no es válido.',
        'lines.*.payment_id.distinct' => 'Un cobro no puede estar dos veces en la liquidación.',
        'lines.*.commission_amount.required' => 'La comisión es obligatoria (0 si no hay).',
        'lines.*.commission_amount.integer' => 'La comisión debe ser un número entero, sin decimales.',
        'lines.*.commission_amount.min' => 'La comisión no puede ser negativa.',
        'lines.*.commission_amount.max' => 'La comisión es demasiado grande.',
        'lines.*.vat_withholding_amount.integer' => 'La retención de IVA debe ser un número entero, sin decimales.',
        'lines.*.vat_withholding_amount.min' => 'La retención de IVA no puede ser negativa.',
        'lines.*.vat_withholding_amount.max' => 'La retención de IVA es demasiado grande.',
        'lines.*.income_withholding_amount.integer' => 'La retención de IRE debe ser un número entero, sin decimales.',
        'lines.*.income_withholding_amount.min' => 'La retención de IRE no puede ser negativa.',
        'lines.*.income_withholding_amount.max' => 'La retención de IRE es demasiado grande.',
    ];
}
