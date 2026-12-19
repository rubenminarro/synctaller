<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Metadatos del adjunto de una liquidación de tarjeta (CON-02b). Nunca la ruta interna ni una URL: se descarga por
 * GET card-settlements/{cardSettlement}/documents/{document}/download.
 */
class CardSettlementDocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'card_settlement_id' => $this->card_settlement_id,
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
