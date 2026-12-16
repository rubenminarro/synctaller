<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\SanitizesImages;
use App\Http\Requests\Concerns\ScansForViruses;
use App\Http\Requests\Concerns\ValidatesFileExtension;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Adjunto de una nota de crédito (FAC-03, historial 2.165): el PDF o el XML del documento emitido, o la foto del
 * talonario. Se validan la extensión, el tipo MIME real del contenido y que coincidan, hasta 10 MB como los documentos
 * de siniestros. Las imágenes se re-codifican (C1, 6.36); el PDF y el XML pasan por el antivirus (C2, 6.37). El XML se
 * guarda y se descarga, nunca se interpreta: tiene que traer la declaración `<?xml …?>` (sin ella el contenido se
 * detecta como texto plano).
 */
class UploadCreditNoteDocumentRequest extends FormRequest
{
    use SanitizesImages, ScansForViruses, ValidatesFileExtension;

    public const MAX_KB = 10240;

    public function authorize(): bool
    {
        return true;
    }

    protected function imageFields(): array
    {
        return ['file' => ['images_only' => true]];
    }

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
                'extensions:pdf,xml,jpg,jpeg,png,webp',
                'mimetypes:application/pdf,text/xml,image/jpeg,image/png,image/webp',
                'max:'.self::MAX_KB,
            ],
            'notes' => ['nullable', 'string', 'max:500', 'regex:/^[\pL\pN\s.,;:()\-#@!?%\/°º&\'"]*$/u'],
        ];
    }

    protected function fileExtensionTypes(): array
    {
        return [
            'file' => [
                'pdf' => 'application/pdf',
                'xml' => 'text/xml',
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
                'extensions' => 'Solo se aceptan archivos PDF, XML, JPG, PNG o WEBP.',
                'mimetypes' => 'El contenido del archivo no es un PDF, XML, JPG, PNG o WEBP válido.',
                'max' => 'El archivo no debe superar los 10 MB.',
            ],
            'notes' => [
                'string' => 'Las notas deben ser un texto válido.',
                'max' => 'Las notas no deben superar los 500 caracteres.',
                'regex' => 'Las notas contienen caracteres no permitidos.',
            ],
        ];
    }
}
