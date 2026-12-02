<?php

namespace App\Http\Requests\Concerns;

use App\Models\Tenant;
use App\Support\Antivirus\VirusScanner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Validator;

/**
 * Antivirus de los archivos subidos que no son imagen (C2, historial 2.119; reglas 6.37): hoy, el PDF de un documento
 * de siniestro. Las imágenes no se analizan: se re-codifican (SanitizesImages, 6.36) y de ellas quedan solo los píxeles.
 *
 * El Form Request lo llama desde `after()`, después de sus reglas: si algo ya falló, no se analiza nada. Con
 * una firma detectada, el campo responde 422; si el antivirus no responde, toda la subida, 503 ANTIVIRUS_UNAVAILABLE.
 * En los dos casos, antes de tocar la base o el disco.
 */
trait ScansForViruses
{
    /**
     * Campos analizados: patrones, con `*` para las listas.
     *
     * @return list<string>
     */
    abstract protected function virusScannedFields(): array;

    protected function scanForViruses(Validator $validator): void
    {
        // Un request que ya se rechaza no llega al antivirus.
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $files = array_filter(Arr::dot($validator->getData()), fn ($value) => $value instanceof UploadedFile);

        foreach ($this->virusScannedFields() as $pattern) {
            $regex = '/^'.str_replace('\*', '[^.]+', preg_quote($pattern, '/')).'$/';

            foreach ($files as $attribute => $file) {
                if (preg_match($regex, (string) $attribute) !== 1) {
                    continue;
                }

                if (str_starts_with((string) $file->getMimeType(), 'image/')) {
                    continue;
                }

                // Sin respuesta del antivirus, AntivirusException (503) corta el request y se registra sola.
                $signature = app(VirusScanner::class)->scan((string) $file->getRealPath());

                if ($signature !== null) {
                    Log::warning('Archivo rechazado por el antivirus.', [
                        'tenant_id' => Tenant::current()?->getKey(),
                        'user_id' => $this->user()?->getKey(),
                        'field' => (string) $attribute,
                        'original_name' => $file->getClientOriginalName(),
                        'signature' => $signature,
                    ]);

                    $validator->errors()->add((string) $attribute, 'El archivo no se aceptó: el antivirus detectó contenido malicioso.');
                }
            }
        }
    }
}
