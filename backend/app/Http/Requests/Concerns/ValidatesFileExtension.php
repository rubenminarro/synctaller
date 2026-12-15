<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * La extensión del nombre de un archivo subido tiene que corresponder a su contenido (FAC-04, historial 2.161): un
 * PNG llamado .pdf, o al revés, se rechaza. Las reglas `extensions` y `mimetypes` revisan cada dato por separado;
 * esto los cruza.
 *
 * El Form Request lo llama desde `after()`, antes del antivirus (ScansForViruses), y solo revisa los campos que
 * pasaron sus reglas.
 */
trait ValidatesFileExtension
{
    /**
     * Por campo, cada extensión aceptada (en minúsculas) y el tipo MIME que debe tener su contenido.
     *
     * @return array<string, array<string, string>>
     */
    abstract protected function fileExtensionTypes(): array;

    protected function validateFileExtensions(Validator $validator): void
    {
        foreach ($this->fileExtensionTypes() as $field => $types) {
            $file = $this->file($field);

            if ($validator->errors()->has($field) || ! $file instanceof UploadedFile) {
                continue;
            }

            $expected = $types[strtolower($file->getClientOriginalExtension())] ?? null;

            if ($expected !== $file->getMimeType()) {
                $validator->errors()->add($field, 'La extensión del archivo no coincide con su contenido.');
            }
        }
    }
}
