<?php

namespace App\Http\Requests;

use App\Enums\ClaimDocumentType;
use App\Http\Requests\Concerns\SanitizesImages;
use App\Http\Requests\Concerns\ScansForViruses;
use App\Http\Requests\Concerns\ValidatesFileExtension;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

/**
 * Subida de un documento de siniestro (decisión E). Se validan la extensión del
 * nombre, el tipo MIME real del contenido y el tamaño. Solo PDF, JPG, PNG y
 * WEBP: SVG y HTML quedan fuera (podrían ejecutar código al abrirse). Límite
 * provisorio de 10 MB (V8). Las imágenes se re-codifican (C1, 6.36) y el PDF pasa por el antivirus (C2, 6.37).
 */
class UploadClaimDocumentRequest extends FormRequest
{
    use SanitizesImages, ScansForViruses, ValidatesFileExtension;

    public const MAX_KB = 10240;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Imágenes del documento: re-codificadas, sin achicar (C1, historial 2.118); el PDF pasa por el antivirus (C2).
     */
    protected function imageFields(): array
    {
        return ['file' => ['images_only' => true]];
    }

    /**
     * Lo que no es imagen (el PDF) pasa por el antivirus (C2, historial 2.119).
     */
    protected function virusScannedFields(): array
    {
        return ['file'];
    }

    public function rules(): array
    {
        return [
            'file' => [
                'required',
                'file',
                'extensions:pdf,jpg,jpeg,png,webp',
                'mimetypes:application/pdf,image/jpeg,image/png,image/webp',
                'max:'.self::MAX_KB,
            ],
            'type' => ['required', Rule::enum(ClaimDocumentType::class)],
            'notes' => ['nullable', 'string', 'max:500', 'regex:/^[\pL\pN\s.,;:()\-#@!?%\/°º&\'"]*$/u'],
        ];
    }

    /**
     * La extensión del nombre tiene que corresponder al contenido: un PNG llamado .pdf (o al revés) se rechaza.
     */
    protected function fileExtensionTypes(): array
    {
        return [
            'file' => [
                'pdf' => 'application/pdf',
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'png' => 'image/png',
                'webp' => 'image/webp',
            ],
        ];
    }

    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->validateFileExtensions($validator),
            // Último: solo se analiza un archivo que pasó todas las validaciones.
            fn (Validator $validator) => $this->scanForViruses($validator),
        ];
    }

    public function messages(): array
    {
        return [
            'file' => [
                'required' => 'El archivo es obligatorio.',
                'file' => 'El archivo no se recibió correctamente.',
                'extensions' => 'Solo se aceptan archivos PDF, JPG, PNG o WEBP.',
                'mimetypes' => 'El contenido del archivo no es un PDF, JPG, PNG o WEBP válido.',
                'max' => 'El archivo no debe superar los 10 MB.',
            ],
            'type' => [
                'required' => 'El tipo de documento es obligatorio.',
                Enum::class => 'El tipo debe ser loss_report, policy, contract, declarant_id, adjuster_report, authorization, photo u other.',
            ],
            'notes' => [
                'string' => 'Las notas deben ser un texto válido.',
                'max' => 'Las notas no deben superar los 500 caracteres.',
                'regex' => 'Las notas contienen caracteres no permitidos.',
            ],
        ];
    }
}
