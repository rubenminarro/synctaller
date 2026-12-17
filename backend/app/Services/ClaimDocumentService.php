<?php

namespace App\Services;

use App\Enums\ClaimStatus;
use App\Exceptions\ClaimException;
use App\Models\Claim;
use App\Models\ClaimDocument;
use App\Models\ClaimRequirementCheck;
use App\Models\User;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Documentos privados de siniestros (M4, decisión E). El archivo lo guarda y lo entrega SecureFileStorage (FAC-04,
 * historial 2.161): disco tenant_private sin URL, nombre interno (UUID), sha256 y descarga auditada. Acá quedan las
 * reglas del siniestro, la carpeta de sus archivos y la baja lógica (el archivo se conserva).
 */
class ClaimDocumentService
{
    public function __construct(
        protected SecureFileStorage $storage
    ) {}

    /**
     * Carpeta de los archivos del siniestro. La raíz del disco es la del taller activo (T4, historial 2.98).
     */
    public static function directoryFor(Claim $claim): string
    {
        return "claims/{$claim->id}";
    }

    public function store(Claim $claim, UploadedFile $file, array $data, User $user): ClaimDocument
    {
        return $this->storage->store($file, self::directoryFor($claim), function (Closure $write) use ($claim, $data, $user) {
            $claim = Claim::whereKey($claim->id)->lockForUpdate()->firstOrFail();

            if ($claim->status === ClaimStatus::CANCELLED) {
                throw new ClaimException(
                    'El siniestro está cancelado y no admite documentos nuevos.',
                    422,
                    'CLAIM_NOT_EDITABLE'
                );
            }

            return ClaimDocument::create([
                'claim_id' => $claim->id,
                'type' => $data['type'],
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
    public function download(ClaimDocument $document, User $user): array
    {
        return $this->storage->download(
            $document,
            $user,
            new ClaimException('El archivo del documento no está disponible.', 404, 'CLAIM_DOCUMENT_FILE_MISSING'),
            [
                'claim_id' => $document->claim_id,
                'type' => $document->type->value,
                'original_name' => $document->original_name,
            ]
        );
    }

    /**
     * Baja lógica con motivo. El archivo se conserva (retención legal pendiente, G10) y deja de poder descargarse.
     */
    public function delete(ClaimDocument $document, string $reason, User $user): void
    {
        DB::transaction(function () use ($document, $reason, $user) {
            $document = ClaimDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();

            // La evidencia de una autorización (M6) o de un requisito marcado (SIN-03) no se da de baja.
            if ($document->insurer_authorization_id !== null || ClaimRequirementCheck::where('claim_document_id', $document->id)->exists()) {
                throw new ClaimException(
                    'El documento respalda una autorización o un requisito de la aseguradora y no puede darse de baja.',
                    409,
                    'CLAIM_DOCUMENT_IN_USE'
                );
            }

            $document->update(['deleted_by' => $user->id, 'deletion_reason' => $reason]);
            $document->delete();
        });
    }
}
