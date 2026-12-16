<?php

namespace App\Services;

use App\Enums\CreditNoteStatus;
use App\Exceptions\InvoiceException;
use App\Models\CreditNoteDocument;
use App\Models\InvoiceCreditNote;
use App\Models\User;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Adjuntos de las notas de crédito (FAC-03, D-05; historial 2.165). El archivo lo guarda y lo entrega
 * SecureFileStorage (FAC-04): disco tenant_private sin URL, nombre interno (UUID), sha256 y descarga auditada. Acá
 * quedan las reglas de la nota y la baja lógica (el archivo se conserva hasta que se responda N-3).
 *
 * Se agregan y se dan de baja solo en una nota vigente y sin verificar. Bloquean la nota, como la verificación: una
 * baja simultánea no deja una nota verificada sin adjuntos.
 */
class CreditNoteDocumentService
{
    public function __construct(
        protected SecureFileStorage $storage
    ) {}

    /**
     * Carpeta de los archivos de la nota. La raíz del disco es la del taller activo (T4, historial 2.98).
     */
    public static function directoryFor(InvoiceCreditNote $creditNote): string
    {
        return "credit-notes/{$creditNote->id}";
    }

    public function store(InvoiceCreditNote $creditNote, UploadedFile $file, array $data, User $user): CreditNoteDocument
    {
        return $this->storage->store($file, self::directoryFor($creditNote), function (Closure $write) use ($creditNote, $data, $user) {
            $creditNote = $this->lockEditable($creditNote);

            return CreditNoteDocument::create([
                'invoice_credit_note_id' => $creditNote->id,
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
    public function download(CreditNoteDocument $document, User $user): array
    {
        return $this->storage->download(
            $document,
            $user,
            new InvoiceException('El archivo del adjunto no está disponible.', 404, 'CREDIT_NOTE_DOCUMENT_FILE_MISSING'),
            [
                'invoice_credit_note_id' => $document->invoice_credit_note_id,
                'original_name' => $document->original_name,
            ]
        );
    }

    /**
     * Baja lógica con motivo. El archivo se conserva (N-3) y deja de poder descargarse.
     */
    public function delete(CreditNoteDocument $document, string $reason, User $user): void
    {
        DB::transaction(function () use ($document, $reason, $user) {
            $this->lockEditable($document->creditNote);
            $document = CreditNoteDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();

            $document->update(['deleted_by' => $user->id, 'deletion_reason' => $reason]);
            $document->delete();
        });
    }

    private function lockEditable(InvoiceCreditNote $creditNote): InvoiceCreditNote
    {
        $creditNote = InvoiceCreditNote::whereKey($creditNote->id)->lockForUpdate()->firstOrFail();

        if ($creditNote->status !== CreditNoteStatus::REGISTERED || $creditNote->verified_at !== null) {
            throw new InvoiceException(
                $creditNote->verified_at !== null
                    ? 'La nota de crédito ya está verificada: sus adjuntos no cambian.'
                    : 'La nota de crédito está anulada: sus adjuntos no cambian.',
                422,
                'CREDIT_NOTE_DOCUMENTS_LOCKED'
            );
        }

        return $creditNote;
    }
}
