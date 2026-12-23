<?php

namespace App\Http\Requests;

use App\Enums\CollectionResult;
use App\Enums\FollowUpStatus;
use App\Enums\InvoiceRecipientType;
use App\Enums\PromiseStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Listado de gestiones de cobranza (COB-06, sección 6 del diseño): filtros por cliente, factura, resultado, responsable,
 * estado del seguimiento y de la promesa, seguimientos hasta una fecha (la agenda) y fechas del contacto.
 */
class IndexCollectionActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'client_id' => ['nullable', 'integer'],
            'recipient_type' => ['nullable', Rule::enum(InvoiceRecipientType::class)],
            'invoice_id' => ['nullable', 'integer'],
            'result' => ['nullable', Rule::enum(CollectionResult::class)],
            'assigned_to' => ['nullable', 'integer'],
            'follow_up_status' => ['nullable', Rule::enum(FollowUpStatus::class)],
            'promise_status' => ['nullable', Rule::enum(PromiseStatus::class)],
            'follow_up_until' => ['nullable', 'date_format:Y-m-d'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'client_id.integer' => 'El cliente debe ser un identificador válido.',
            'recipient_type.enum' => 'El destinatario debe ser customer o insurer.',
            'invoice_id.integer' => 'La factura debe ser un identificador válido.',
            'result.enum' => 'El resultado debe ser promise, contacted, no_answer, dispute, wrong_contact u other.',
            'assigned_to.integer' => 'El responsable debe ser un identificador válido.',
            'follow_up_status.enum' => 'El estado del seguimiento debe ser pending o done.',
            'promise_status.enum' => 'El estado de la promesa debe ser pending, kept o broken.',
            'follow_up_until.date_format' => 'La fecha del seguimiento debe tener el formato AAAA-MM-DD.',
            'date_from.date_format' => 'La fecha desde debe tener el formato AAAA-MM-DD.',
            'date_to.date_format' => 'La fecha hasta debe tener el formato AAAA-MM-DD.',
            'date_to.after_or_equal' => 'La fecha hasta no puede ser anterior a la fecha desde.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
            'per_page.min' => 'La cantidad por página debe ser al menos 1.',
            'per_page.max' => 'La cantidad por página no puede superar 100.',
        ];
    }
}
