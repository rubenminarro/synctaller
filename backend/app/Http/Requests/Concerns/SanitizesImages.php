<?php

namespace App\Http\Requests\Concerns;

use App\Support\ImageSanitizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/**
 * Re-codifica las imágenes de un Form Request al validarlo (C1, historial 2.118; reglas 6.36). Cada archivo que pasa
 * sus reglas se reemplaza en los datos validados por su versión re-codificada (ImageSanitizer): el controller guarda
 * `validated()`, nunca el archivo tal como llegó. Si no se puede re-codificar, el campo responde 422 con el motivo,
 * antes de tocar la base o el disco.
 */
trait SanitizesImages
{
    /**
     * Campos de imagen: patrón (con `*` para las listas) => opciones.
     * `max_side`: lado máximo en px (las fotos se achican); `types`: tipos IMAGETYPE_* aceptados (vacío, JPEG, PNG y
     * WEBP); `images_only`: un archivo que no es imagen (el PDF de un documento) se deja pasar sin tocar.
     *
     * @return array<string, array{max_side?: int|null, types?: list<int>, images_only?: bool}>
     */
    abstract protected function imageFields(): array;

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $validator) => $this->sanitizeImages($validator));
    }

    private function sanitizeImages(Validator $validator): void
    {
        $files = array_filter(Arr::dot($validator->getData()), fn ($value) => $value instanceof UploadedFile);

        foreach ($this->imageFields() as $pattern => $options) {
            $regex = '/^'.str_replace('\*', '[^.]+', preg_quote($pattern, '/')).'$/';

            foreach ($files as $attribute => $file) {
                if (preg_match($regex, (string) $attribute) !== 1 || $validator->errors()->has($attribute)) {
                    continue;
                }

                if (($options['images_only'] ?? false) && ! str_starts_with((string) $file->getMimeType(), 'image/')) {
                    continue;
                }

                try {
                    $validator->setValue((string) $attribute, ImageSanitizer::sanitize($file, $options['max_side'] ?? null, $options['types'] ?? []));
                } catch (InvalidArgumentException $e) {
                    $validator->errors()->add((string) $attribute, $e->getMessage());
                }
            }
        }
    }
}
