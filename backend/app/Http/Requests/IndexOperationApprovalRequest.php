<?php

namespace App\Http\Requests;

use App\Enums\OperationApprovalStatus;
use App\Enums\SensitiveOperation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Bandeja de solicitudes (SEG-04). Sin `status` lista las pendientes; `status=all`, todas.
 */
class IndexOperationApprovalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in([...OperationApprovalStatus::values(), 'all'])],
            'operation' => ['nullable', Rule::enum(SensitiveOperation::class)],
            'requested_by' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'status.in' => 'El estado debe ser pending, approved, rejected, withdrawn o all.',
            'operation' => 'La operación no es válida.',
            'requested_by.integer' => 'El ID del solicitante debe ser un número entero.',
            'date_from.date_format' => 'La fecha desde debe tener el formato AAAA-MM-DD.',
            'date_to.date_format' => 'La fecha hasta debe tener el formato AAAA-MM-DD.',
            'date_to.after_or_equal' => 'La fecha hasta debe ser igual o posterior a la fecha desde.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
            'per_page.min' => 'La cantidad por página debe ser al menos 1.',
            'per_page.max' => 'La cantidad por página no puede superar 100.',
        ];
    }

    public function status(): ?OperationApprovalStatus
    {
        $status = $this->input('status', OperationApprovalStatus::PENDING->value);

        return $status === 'all' ? null : OperationApprovalStatus::from($status);
    }
}
