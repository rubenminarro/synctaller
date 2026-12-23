<?php

namespace App\Http\Requests;

/**
 * Reporte de aseguradoras (ASE-03): período por fecha del siniestro (por defecto, el mes en curso) y filtro opcional
 * por aseguradora.
 */
class InsurersReportRequest extends ReportRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'insurer_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'insurer_id.integer' => 'La aseguradora no es válida.',
        ];
    }

    public function insurerId(): ?int
    {
        return $this->filled('insurer_id') ? (int) $this->insurer_id : null;
    }
}
