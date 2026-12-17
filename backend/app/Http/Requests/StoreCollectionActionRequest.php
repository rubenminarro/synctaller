<?php

namespace App\Http\Requests;

use App\Enums\CollectionChannel;
use App\Enums\CollectionResult;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Alta de una gestión de cobranza (COB-06, reglas 7 a 12 y 16): la factura, si se indica, es del mismo cliente y está
 * emitida; con el resultado "promesa", el importe y la fecha prometidos son obligatorios, y con otro van vacíos.
 */
class StoreCollectionActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $promise = CollectionResult::PROMISE->value;

        return [
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'invoice_id' => ['nullable', 'integer'],
            'contacted_at' => ['nullable', 'date', 'before_or_equal:now'],
            'channel' => ['required', Rule::enum(CollectionChannel::class)],
            'result' => ['required', Rule::enum(CollectionResult::class)],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:5000'],
            // Guaraníes: sin decimales.
            'promised_amount' => ["required_if:result,{$promise}", "prohibited_unless:result,{$promise}", 'nullable', 'integer', 'min:1', 'max:999999999999'],
            'promised_date' => ["required_if:result,{$promise}", "prohibited_unless:result,{$promise}", 'nullable', 'date_format:Y-m-d'],
            'next_contact_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'assigned_to' => ['nullable', 'integer', CollectionActionRules::assignee()],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ($this->filled('invoice_id')) {
                    $invoice = Invoice::find($this->integer('invoice_id'));

                    if ($invoice === null || $invoice->client_id !== $this->integer('client_id') || $invoice->status !== InvoiceStatus::ISSUED) {
                        $validator->errors()->add('invoice_id', 'La factura debe ser una factura emitida del mismo cliente.');
                    }
                }

                $contacted = $this->filled('contacted_at') ? Carbon::parse($this->input('contacted_at')) : now();

                if ($this->filled('promised_date') && $this->input('promised_date') < $contacted->toDateString()) {
                    $validator->errors()->add('promised_date', 'La fecha prometida no puede ser anterior al contacto.');
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            ...CollectionActionRules::MESSAGES,
            'client_id.required' => 'El cliente es obligatorio.',
            'client_id.integer' => 'El cliente no es válido.',
            'client_id.exists' => 'El cliente no existe.',
            'invoice_id.integer' => 'La factura no es válida.',
            'contacted_at.date' => 'La fecha del contacto no es válida.',
            'contacted_at.before_or_equal' => 'La fecha del contacto no puede ser futura.',
            'channel.required' => 'El canal es obligatorio.',
            'channel.enum' => 'El canal debe ser phone, whatsapp, email, in_person u other.',
            'result.required' => 'El resultado es obligatorio.',
            'result.enum' => 'El resultado debe ser promise, contacted, no_answer, dispute, wrong_contact u other.',
            'promised_amount.required_if' => 'El importe prometido es obligatorio con una promesa de pago.',
            'promised_amount.prohibited_unless' => 'El importe prometido solo va con una promesa de pago.',
            'promised_amount.integer' => 'El importe prometido debe ser un número entero (guaraníes, sin decimales).',
            'promised_amount.min' => 'El importe prometido debe ser mayor a cero.',
            'promised_amount.max' => 'El importe prometido supera el máximo permitido.',
            'promised_date.required_if' => 'La fecha prometida es obligatoria con una promesa de pago.',
            'promised_date.prohibited_unless' => 'La fecha prometida solo va con una promesa de pago.',
            'promised_date.date_format' => 'La fecha prometida debe tener el formato AAAA-MM-DD.',
        ];
    }
}
