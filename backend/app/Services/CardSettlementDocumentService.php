<?php

namespace App\Services;

use App\Enums\CardSettlementStatus;
use App\Exceptions\PaymentSettlementException;
use App\Models\CardSettlement;
use App\Models\CardSettlementDocument;
use App\Models\User;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Adjuntos de las liquidaciones de tarjeta (CON-02b, P-5 y Q-2): la factura-liquidación de la procesadora puede
 * llegar después del extracto, así que se sube aparte del registro. Como los de las notas de crédito (FAC-03): el
 * archivo lo guarda y lo entrega `SecureFileStorage`, y la baja es lógica (el archivo se conserva, N-3).
 *
 * Se agregan y se dan de baja solo en una liquidación vigente (no anulada). Bloquean la liquidación, como su anulación.
 */
class CardSettlementDocumentService
{
    public function __construct(
        protected SecureFileStorage $storage
    ) {}

    /**
     * Carpeta de los archivos de la liquidación. La raíz del disco es la del taller activo (T4, historial 2.98).
     */
    public static function directoryFor(CardSettlement $settlement): string
    {
        return "card-settlements/{$settlement->id}";
    }

    public function store(CardSettlement $settlement, UploadedFile $file, array $data, User $user): CardSettlementDocument
    {
        return $this->storage->store($file, self::directoryFor($settlement), function (Closure $write) use ($settlement, $data, $user) {
            $settlement = $this->lockOpen($settlement);

            return CardSettlementDocument::create([
                'card_settlement_id' => $settlement->id,
                ...$write(),
                'notes' => $data['notes'] ?? null,
                'uploaded_by' => $user->id,
            ])->load('uploader');
        });
    }

    /**
     * Contenido para descargar. Deja el registro `downloaded` en la auditoría.
     *
     * @return array{filename: string, content: string, mime: string}
     */
    public function download(CardSettlementDocument $document, User $user): array
    {
        return $this->storage->download(
            $document,
            $user,
            new PaymentSettlementException('El archivo del adjunto no está disponible.', 404, 'CARD_SETTLEMENT_DOCUMENT_FILE_MISSING'),
            [
                'card_settlement_id' => $document->card_settlement_id,
                'original_name' => $document->original_name,
            ]
        );
    }

    /**
     * Baja lógica con motivo. El archivo se conserva (N-3) y deja de poder descargarse.
     */
    public function delete(CardSettlementDocument $document, string $reason, User $user): void
    {
        DB::transaction(function () use ($document, $reason, $user) {
            $this->lockOpen($document->cardSettlement);
            $document = CardSettlementDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();

            $document->update(['deleted_by' => $user->id, 'deletion_reason' => $reason]);
            $document->delete();
        });
    }

    private function lockOpen(CardSettlement $settlement): CardSettlement
    {
        $settlement = CardSettlement::whereKey($settlement->id)->lockForUpdate()->firstOrFail();

        if ($settlement->status === CardSettlementStatus::CANCELLED) {
            throw new PaymentSettlementException(
                'La liquidación está anulada: sus adjuntos no cambian.',
                422,
                'CARD_SETTLEMENT_DOCUMENTS_LOCKED'
            );
        }

        return $settlement;
    }
}
