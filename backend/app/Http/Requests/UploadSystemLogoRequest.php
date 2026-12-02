<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\SanitizesImages;
use Illuminate\Foundation\Http\FormRequest;

class UploadSystemLogoRequest extends FormRequest
{
    use SanitizesImages;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Logo: re-codificado (un PNG transparente lo procesa además LogoImage) (C1, historial 2.118).
     */
    protected function imageFields(): array
    {
        return ['logo' => ['types' => [IMAGETYPE_PNG, IMAGETYPE_JPEG]]];
    }

    public function rules(): array
    {
        // Solo PNG y JPG: los formatos que dompdf dibuja bien en los PDF.
        return [
            'logo' => ['required', 'file', 'image', 'mimes:png,jpg,jpeg', 'max:2048'],
        ];
    }

    public function messages(): array
    {
        return [
            'logo' => [
                'required' => 'Seleccioná el archivo del logo.',
                'file' => 'El logo debe ser un archivo.',
                'image' => 'El logo debe ser una imagen PNG o JPG.',
                'mimes' => 'El logo debe ser una imagen PNG o JPG.',
                'max' => 'El logo no debe superar los 2 MB.',
            ],
        ];
    }
}
