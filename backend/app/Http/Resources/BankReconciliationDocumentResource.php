<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Metadatos del extracto adjunto a una conciliación (CON-04, P-8). Nunca la ruta interna ni una URL: se descarga por
 * GET bank-reconciliations/{bankReconciliation}/documents/{document}.
 */
class BankReconciliationDocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'bank_reconciliation_id' => $this->bank_reconciliation_id,
            'original_name' => $this->original_name,
            'mime' => $this->mime,
            'size' => $this->size,
            'sha256' => $this->sha256,
            'notes' => $this->notes,
            'uploaded_by' => $this->uploader === null ? null : ['id' => $this->uploader->id, 'name' => $this->uploader->name],
            'created_at' => $this->created_at,
        ];
    }
}
