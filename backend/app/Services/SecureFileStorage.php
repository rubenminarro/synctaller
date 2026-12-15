<?php

namespace App\Services;

use App\Enums\AuditEvent;
use App\Exceptions\AppException;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Almacenamiento seguro de documentos subidos por los usuarios (FAC-04, historial 2.161), extraído de los documentos
 * de siniestros (M4, decisión E). Disco `tenant_private`, sin URL: el archivo se guarda con un nombre interno (UUID)
 * y su sha256, y se descarga solo por la API, con cada descarga auditada. Las validaciones del archivo (extensión
 * según el contenido, re-codificación de imágenes y antivirus) las hace el Form Request antes de llegar acá.
 *
 * El registro de cada módulo guarda lo que devuelve `store()` en sus columnas `original_name`, `path`, `mime`, `size`
 * y `sha256`; `download()` lee `original_name`, `path` y `mime`.
 */
class SecureFileStorage
{
    public const DISK = 'tenant_private';

    public function __construct(
        protected AuditLogger $auditLogger
    ) {}

    /**
     * Guarda el archivo y su registro en una transacción. `$persist` hace los bloqueos y comprobaciones del módulo,
     * llama a `$write()` para escribir el archivo (recibe sus datos) y devuelve el registro creado. Si algo falla
     * después de escribir, el archivo se borra: no quedan archivos huérfanos.
     *
     * @template TModel of Model
     *
     * @param  string  $directory  Carpeta dentro del disco del taller activo (T4, historial 2.98), p. ej. `claims/5`.
     * @param  Closure(Closure(): array{original_name: string, path: string, mime: string, size: int, sha256: string}): TModel  $persist
     * @return TModel
     */
    public function store(UploadedFile $file, string $directory, Closure $persist): Model
    {
        // Extensión según el tipo real del contenido (no la del nombre que mandó el cliente).
        $extension = $file->extension() === 'jpeg' ? 'jpg' : $file->extension();
        $path = trim($directory, '/').'/'.Str::uuid().".{$extension}";
        $stored = false;

        $write = function () use ($file, $path, &$stored): array {
            $content = $file->get();

            Storage::disk(self::DISK)->put($path, $content);
            $stored = true;

            return [
                'original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
                'path' => $path,
                'mime' => $file->getMimeType(),
                'size' => strlen($content),
                'sha256' => hash('sha256', $content),
            ];
        };

        try {
            return DB::transaction(fn () => $persist($write));
        } catch (Throwable $e) {
            if ($stored) {
                Storage::disk(self::DISK)->delete($path);
            }

            throw $e;
        }
    }

    /**
     * Contenido para descargar como adjunto (`FileResponse::storedFileResponse`). Deja el registro `downloaded` en la
     * auditoría, con `$auditContext` como datos. Sin archivo, lanza `$missing` (404 con el `error_code` del módulo).
     *
     * @param  array<string, mixed>  $auditContext
     * @return array{filename: string, content: string, mime: string}
     */
    public function download(Model $document, User $user, AppException $missing, array $auditContext): array
    {
        $disk = Storage::disk(self::DISK);

        if (! $disk->exists($document->path)) {
            throw $missing;
        }

        $this->auditLogger->record(AuditEvent::DOWNLOADED, $document, null, $auditContext, $user);

        return [
            'filename' => self::safeFileName($document->original_name),
            'content' => $disk->get($document->path),
            'mime' => $document->mime,
        ];
    }

    /**
     * Nombre para Content-Disposition: sin comillas, barras ni caracteres de control.
     */
    public static function safeFileName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', '', $name);

        return trim($name) !== '' ? trim($name) : 'documento';
    }
}
