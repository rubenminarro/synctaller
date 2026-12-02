<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\SanitizesImages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * Favicon: solo PNG cuadrado (16 a 1024 px), hasta 512 KB, re-codificado (C1, historial 2.118). SVG e ICO quedaron
 * fuera: el archivo es público y un SVG podría ejecutar código si alguien abre su URL; GD no re-codifica ninguno de los dos.
 */
class UploadSystemFaviconRequest extends FormRequest
{
    use SanitizesImages;

    private const MIN_SIZE = 16;

    private const MAX_SIZE = 1024;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Favicon: solo PNG, re-codificado (C1, historial 2.118).
     */
    protected function imageFields(): array
    {
        return ['favicon' => ['types' => [IMAGETYPE_PNG]]];
    }

    public function rules(): array
    {
        return [
            'favicon' => ['required', 'file', 'extensions:png', 'mimes:png', 'max:512'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $file = $this->file('favicon');

                if ($validator->errors()->has('favicon') || ! $file instanceof UploadedFile) {
                    return;
                }

                $error = $this->bitmapError($file->getRealPath());

                if ($error) {
                    $validator->errors()->add('favicon', $error);
                }
            },
        ];
    }

    private function bitmapError(string $path): ?string
    {
        $size = @getimagesize($path);

        if ($size === false) {
            return 'El favicon debe ser una imagen PNG válida.';
        }

        [$width, $height] = $size;

        if ($width !== $height) {
            return "El favicon debe ser cuadrado (la imagen mide {$width}×{$height} px).";
        }

        if ($width < self::MIN_SIZE || $width > self::MAX_SIZE) {
            return 'El favicon debe medir entre '.self::MIN_SIZE.' y '.self::MAX_SIZE.' px de lado.';
        }

        return null;
    }

    public function messages(): array
    {
        return [
            'favicon' => [
                'required' => 'Seleccioná el archivo del favicon.',
                'file' => 'El favicon debe ser un archivo.',
                'extensions' => 'El favicon debe ser una imagen PNG.',
                'mimes' => 'El favicon debe ser una imagen PNG.',
                'max' => 'El favicon no debe superar los 512 KB.',
            ],
        ];
    }
}
