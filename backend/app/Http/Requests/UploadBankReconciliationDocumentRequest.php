<?php

namespace App\Http\Requests;

/**
 * Extracto adjunto a una conciliación (CON-04, P-8): PDF o imagen hasta 10 MB, con las mismas validaciones que los
 * adjuntos de las notas de crédito (FAC-03) salvo el XML: extensión y contenido real coincidentes, imágenes
 * re-codificadas (C1, 6.36) y PDF por el antivirus (C2, 6.37).
 */
class UploadBankReconciliationDocumentRequest extends UploadCreditNoteDocumentRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'file' => [
                'required',
                'file',
                'extensions:pdf,jpg,jpeg,png,webp',
                'mimetypes:application/pdf,image/jpeg,image/png,image/webp',
                'max:'.self::MAX_KB,
            ],
        ];
    }

    protected function fileExtensionTypes(): array
    {
        $types = parent::fileExtensionTypes();
        unset($types['file']['xml']);

        return $types;
    }

    public function messages(): array
    {
        $messages = parent::messages();
        $messages['file']['extensions'] = 'Solo se aceptan archivos PDF, JPG, PNG o WEBP.';
        $messages['file']['mimetypes'] = 'El contenido del archivo no es un PDF, JPG, PNG o WEBP válido.';

        return $messages;
    }
}
