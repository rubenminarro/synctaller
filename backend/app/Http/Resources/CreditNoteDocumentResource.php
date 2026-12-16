<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Metadatos del adjunto de una nota de crédito (FAC-03). Nunca la ruta interna ni una URL: se descarga por
 * GET invoices/{invoice}/credit-notes/{creditNote}/documents/{document}/download.
 */
class CreditNoteDocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'credit_note_id' => $this->invoice_credit_note_id,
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
