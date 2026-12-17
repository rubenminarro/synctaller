<?php

namespace App\Http\Requests;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Estado de cuenta del cliente (COB-05): período opcional, con los mismos nombres y mensajes que los reportes. Sin
 * fechas, toda la historia; la pantalla propone los últimos 3 meses (P-2).
 */
class ClientStatementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'format' => ['nullable', 'in:json,csv,pdf'],
        ];
    }

    public function messages(): array
    {
        return [
            'date_from' => [
                'date_format' => 'La fecha desde debe tener el formato AAAA-MM-DD.',
            ],
            'date_to' => [
                'date_format' => 'La fecha hasta debe tener el formato AAAA-MM-DD.',
                'after_or_equal' => 'La fecha hasta debe ser igual o posterior a la fecha desde.',
            ],
            'format' => [
                'in' => 'El formato debe ser json, csv o pdf.',
            ],
        ];
    }

    public function from(): ?CarbonInterface
    {
        return $this->filled('date_from') ? Carbon::parse($this->date_from) : null;
    }

    public function to(): ?CarbonInterface
    {
        return $this->filled('date_to') ? Carbon::parse($this->date_to) : null;
    }
}
