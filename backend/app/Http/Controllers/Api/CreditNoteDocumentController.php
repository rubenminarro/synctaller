<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DestroyCreditNoteDocumentRequest;
use App\Http\Requests\UploadCreditNoteDocumentRequest;
use App\Http\Resources\CreditNoteDocumentResource;
use App\Models\CreditNoteDocument;
use App\Models\Invoice;
use App\Models\InvoiceCreditNote;
use App\Services\CreditNoteDocumentService;
use App\Traits\ApiResponse;
use App\Traits\FileResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Adjuntos de una nota de crédito (FAC-03), en invoices/{invoice}/credit-notes/{creditNote}/documents, con
 * scopeBindings: un adjunto de otra nota o dado de baja responde 404. Se listan dentro de la nota (invoices.show).
 */
class CreditNoteDocumentController extends Controller implements HasMiddleware
{
    use ApiResponse, FileResponse;

    public function __construct(
        protected CreditNoteDocumentService $documentService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:credit-note-documents.store', only: ['store']),
            new Middleware('permission:credit-note-documents.download', only: ['download']),
            new Middleware('permission:credit-note-documents.destroy', only: ['destroy']),
        ];
    }

    public function store(UploadCreditNoteDocumentRequest $request, Invoice $invoice, InvoiceCreditNote $creditNote)
    {
        $document = $this->documentService->store($creditNote, $request->validated('file'), $request->validated(), $request->user());

        return $this->successResponse(
            'Adjunto subido correctamente.',
            new CreditNoteDocumentResource($document),
            201
        );
    }

    public function download(Request $request, Invoice $invoice, InvoiceCreditNote $creditNote, CreditNoteDocument $document)
    {
        return $this->storedFileResponse($this->documentService->download($document, $request->user()));
    }

    public function destroy(DestroyCreditNoteDocumentRequest $request, Invoice $invoice, InvoiceCreditNote $creditNote, CreditNoteDocument $document)
    {
        $this->documentService->delete($document, $request->validated('reason'), $request->user());

        return $this->successResponse(
            'Adjunto dado de baja correctamente.',
            null,
            200
        );
    }
}
