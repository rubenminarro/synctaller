<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Devolución de dinero de un saldo a favor (COB-07, reglas 9 a 11): importe, medio, fecha y motivo; en transferencia o
 * cheque, la cuenta del taller de la que sale y la referencia. En efectivo, la caja la resuelve el servicio (siempre una
 * abierta, P-4). Importes en guaraníes enteros.
 */
class RefundClientCreditRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $bankMethod = fn () => in_array($this->input('method'), [PaymentMethod::TRANSFER->value, PaymentMethod::CHECK->value], true);

        return [
            'amount' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'method' => ['required', Rule::in([PaymentMethod::CASH->value, PaymentMethod::TRANSFER->value, PaymentMethod::CHECK->value])],
            'refund_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'bank_account_id' => [Rule::requiredIf($bankMethod), 'nullable', 'integer', 'exists:bank_accounts,id'],
            'reference' => [Rule::requiredIf($bankMethod), 'nullable', 'string', 'max:100', 'regex:/^[\pL\pN\s.\-\/#]*$/u'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'cash_session_id' => CashSessionField::RULES,
        ];
    }

    public function messages(): array
    {
        return [
            ...CashSessionField::MESSAGES,
            'amount.required' => 'El importe es obligatorio.',
            'amount.integer' => 'El importe debe ser un número entero, sin decimales.',
            'amount.min' => 'El importe debe ser mayor que cero.',
            'amount.max' => 'El importe es demasiado grande.',
            'method.required' => 'El medio de la devolución es obligatorio.',
            'method.in' => 'La devolución se hace en efectivo, por transferencia o con cheque.',
            'refund_date.date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            'refund_date.before_or_equal' => 'La fecha no puede ser futura.',
            'bank_account_id.required' => 'Elija la cuenta del taller de la que sale el dinero.',
            'bank_account_id.integer' => 'La cuenta no es válida.',
            'bank_account_id.exists' => 'La cuenta no existe.',
            'reference.required' => 'La referencia (operación o número de cheque) es obligatoria.',
            'reference.string' => 'La referencia debe ser un texto válido.',
            'reference.max' => 'La referencia no debe superar los 100 caracteres.',
            'reference.regex' => 'La referencia contiene caracteres no permitidos.',
            'reason.required' => 'El motivo de la devolución es obligatorio.',
            'reason.string' => 'El motivo debe ser un texto válido.',
            'reason.min' => 'El motivo debe tener al menos 3 caracteres.',
            'reason.max' => 'El motivo no debe superar los 1000 caracteres.',
        ];
    }
}
