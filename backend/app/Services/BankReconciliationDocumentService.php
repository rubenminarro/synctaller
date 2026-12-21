<?php

namespace App\Services;

use App\Enums\BankReconciliationStatus;
use App\Exceptions\BankReconciliationException;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationDocument;
use App\Models\User;
use Closure;
use Illuminate\Http\UploadedFile;

/**
 * Extractos adjuntos a las conciliaciones (CON-04, P-8): opcionales, uno o varios. Como los adjuntos de las
 * liquidaciones de tarjeta (CON-02b): el archivo lo guarda y lo entrega `SecureFileStorage`. Se agregan solo mientras
 * la conciliación está abierta (`BANK_RECONCILIATION_NOT_OPEN`).
 */
class BankReconciliationDocumentService
{
    public function __construct(
        protected SecureFileStorage $storage
    ) {}

    /**
     * Carpeta de los archivos de la conciliación. La raíz del disco es la del taller activo (T4, historial 2.98).
     */
    public static function directoryFor(BankReconciliation $reconciliation): string
    {
        return "bank-reconciliations/{$reconciliation->id}";
    }

    public function store(BankReconciliation $reconciliation, UploadedFile $file, array $data, User $user): BankReconciliationDocument
    {
        return $this->storage->store($file, self::directoryFor($reconciliation), function (Closure $write) use ($reconciliation, $data, $user) {
            $reconciliation = BankReconciliation::whereKey($reconciliation->id)->lockForUpdate()->firstOrFail();

            if ($reconciliation->status !== BankReconciliationStatus::OPEN) {
                throw new BankReconciliationException(
                    'La conciliación no está abierta: no admite adjuntos nuevos.',
                    409,
                    'BANK_RECONCILIATION_NOT_OPEN'
                );
            }

            return BankReconciliationDocument::create([
                'bank_reconciliation_id' => $reconciliation->id,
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
    public function download(BankReconciliationDocument $document, User $user): array
    {
        return $this->storage->download(
            $document,
            $user,
            new BankReconciliationException('El archivo del adjunto no está disponible.', 404, 'BANK_RECONCILIATION_DOCUMENT_FILE_MISSING'),
            [
                'bank_reconciliation_id' => $document->bank_reconciliation_id,
                'original_name' => $document->original_name,
            ]
        );
    }
}
