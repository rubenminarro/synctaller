<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethod;
use App\Enums\WithholdingTax;
use Illuminate\Validation\Rule;

/**
 * Reglas y mensajes de un lote de pago (CON-03, reglas 1 a 5 del diseño), compartidos por el registro y la vista previa
 * (regla 6). En la vista previa alcanzan el pagador y las líneas: el resto de la cabecera es opcional. Los importes son
 * guaraníes enteros. Que cada factura sea del pagador, esté emitida y tenga saldo, y que los cobros sumen la
 * transferencia, lo comprueba el servicio.
 */
final class PaymentBatchRules
{
    public const MIN_INVOICES = 2;

    public const MAX_LINES = 100;

    private const AMOUNT = ['integer', 'min:1', 'max:999999999999'];

    public static function rules(bool $preview): array
    {
        $header = $preview ? ['nullable'] : ['required'];

        return [
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'method' => [...$header, Rule::in([PaymentMethod::TRANSFER->value, PaymentMethod::CHECK->value])],
            'batch_date' => [...$header, 'date_format:Y-m-d', 'before_or_equal:today'],
            'reference' => [...$header, 'string', 'max:100', 'regex:/^[\pL\pN\s.\-\/#]*$/u'],
            'bank' => [
                Rule::requiredIf(fn () => ! $preview && request()->input('method') === PaymentMethod::CHECK->value),
                'nullable',
                'string',
                'max:100',
                'regex:/^[\pL\pN\s.,\-&()]*$/u',
            ],
            'transfer_amount' => [...$header, ...self::AMOUNT],
            'notes' => ['nullable', 'string', 'max:1000'],
            // COB-03: la caja, cuando el usuario tiene varias abiertas.
            'cash_session_id' => CashSessionField::RULES,
            // COB-07, regla 4 (P-6): con la marca, lo que no se imputa queda como saldo a favor y el lote puede tener menos
            // de dos facturas, incluso ninguna.
            'credit_remainder' => ['sometimes', 'boolean'],
            'payments' => [
                Rule::requiredIf(fn () => ! request()->boolean('credit_remainder')),
                'array',
                'min:'.(request()->boolean('credit_remainder') ? 0 : self::MIN_INVOICES),
                'max:'.self::MAX_LINES,
            ],
            'payments.*' => ['array:invoice_id,amount'],
            'payments.*.invoice_id' => ['required', 'integer', 'distinct', 'exists:invoices,id'],
            'payments.*.amount' => ['required', ...self::AMOUNT],
            'withholdings' => ['nullable', 'array', 'max:'.self::MAX_LINES],
            'withholdings.*' => ['array:invoice_id,tax,amount,certificate_number,certificate_stamp_number,withholding_date'],
            'withholdings.*.invoice_id' => ['required', 'integer'],
            'withholdings.*.tax' => ['required', Rule::enum(WithholdingTax::class)],
            'withholdings.*.amount' => ['required', ...self::AMOUNT],
            'withholdings.*.certificate_number' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9\-\/.]+$/'],
            'withholdings.*.certificate_stamp_number' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9\-\/.]+$/'],
            'withholdings.*.withholding_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }

    public const MESSAGES = [
        ...CashSessionField::MESSAGES,
        'client_id.required' => 'Elija el pagador del lote.',
        'client_id.integer' => 'El pagador no es válido.',
        'client_id.exists' => 'El pagador no existe.',
        'method.required' => 'El medio del lote es obligatorio.',
        'method.in' => 'Un lote es una transferencia o un cheque.',
        'batch_date.required' => 'La fecha del lote es obligatoria.',
        'batch_date.date_format' => 'La fecha del lote debe tener el formato AAAA-MM-DD.',
        'batch_date.before_or_equal' => 'La fecha del lote no puede ser futura.',
        'reference.required' => 'La referencia (operación o número de cheque) es obligatoria.',
        'reference.string' => 'La referencia debe ser un texto válido.',
        'reference.max' => 'La referencia no debe superar los 100 caracteres.',
        'reference.regex' => 'La referencia contiene caracteres no permitidos.',
        'bank.required' => 'El banco es obligatorio en un cheque.',
        'bank.string' => 'El banco debe ser un texto válido.',
        'bank.max' => 'El banco no debe superar los 100 caracteres.',
        'bank.regex' => 'El banco contiene caracteres no permitidos.',
        'transfer_amount.required' => 'El importe de la transferencia es obligatorio.',
        'transfer_amount.integer' => 'El importe de la transferencia debe ser un número entero, sin decimales.',
        'transfer_amount.min' => 'El importe de la transferencia debe ser mayor que cero.',
        'transfer_amount.max' => 'El importe de la transferencia es demasiado grande.',
        'notes.string' => 'Las notas deben ser texto.',
        'notes.max' => 'Las notas no deben superar los 1000 caracteres.',
        'payments.required' => 'Cargue el cobro de al menos dos facturas.',
        'payments.array' => 'Los cobros del lote no son válidos.',
        'payments.min' => 'Un lote paga al menos dos facturas: para una sola, registre un cobro común o marque que el remanente queda como saldo a favor.',
        'credit_remainder.boolean' => 'La marca del remanente como saldo a favor no es válida.',
        'payments.max' => 'Un lote no puede tener más de '.self::MAX_LINES.' facturas.',
        'payments.*.array' => 'La línea de cobro no es válida.',
        'payments.*.invoice_id.required' => 'Falta la factura de la línea.',
        'payments.*.invoice_id.integer' => 'La factura de la línea no es válida.',
        'payments.*.invoice_id.distinct' => 'Una factura no puede estar dos veces en el lote.',
        'payments.*.invoice_id.exists' => 'La factura de la línea no existe.',
        'payments.*.amount.required' => 'El importe del cobro es obligatorio.',
        'payments.*.amount.integer' => 'El importe del cobro debe ser un número entero, sin decimales.',
        'payments.*.amount.min' => 'El importe del cobro debe ser mayor que cero.',
        'payments.*.amount.max' => 'El importe del cobro es demasiado grande.',
        'withholdings.array' => 'Las retenciones del lote no son válidas.',
        'withholdings.max' => 'Un lote no puede tener más de '.self::MAX_LINES.' retenciones.',
        'withholdings.*.array' => 'La línea de retención no es válida.',
        'withholdings.*.invoice_id.required' => 'Falta la factura de la retención.',
        'withholdings.*.invoice_id.integer' => 'La factura de la retención no es válida.',
        'withholdings.*.tax.required' => 'Indique el impuesto retenido.',
        'withholdings.*.tax.enum' => 'El impuesto debe ser vat (IVA) o income (renta).',
        'withholdings.*.amount.required' => 'El importe retenido es obligatorio.',
        'withholdings.*.amount.integer' => 'El importe retenido debe ser un número entero de guaraníes.',
        'withholdings.*.amount.min' => 'El importe retenido debe ser mayor a cero.',
        'withholdings.*.amount.max' => 'El importe retenido es demasiado alto.',
        'withholdings.*.certificate_number.required' => 'El número del comprobante de retención es obligatorio.',
        'withholdings.*.certificate_number.max' => 'El número del comprobante no debe superar los 30 caracteres.',
        'withholdings.*.certificate_number.regex' => 'El número del comprobante solo admite letras, números, guiones, barras y puntos.',
        'withholdings.*.certificate_stamp_number.required' => 'El timbrado del comprobante de retención es obligatorio.',
        'withholdings.*.certificate_stamp_number.max' => 'El timbrado no debe superar los 30 caracteres.',
        'withholdings.*.certificate_stamp_number.regex' => 'El timbrado solo admite letras, números, guiones, barras y puntos.',
        'withholdings.*.withholding_date.required' => 'La fecha de la retención es obligatoria.',
        'withholdings.*.withholding_date.date_format' => 'La fecha de la retención debe tener el formato AAAA-MM-DD.',
        'withholdings.*.withholding_date.before_or_equal' => 'La fecha de la retención no puede ser futura.',
    ];
}
