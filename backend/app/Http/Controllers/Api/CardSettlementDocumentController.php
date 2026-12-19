<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DestroyCreditNoteDocumentRequest;
use App\Http\Requests\UploadCreditNoteDocumentRequest;
use App\Http\Resources\CardSettlementDocumentResource;
use App\Models\CardSettlement;
use App\Models\CardSettlementDocument;
use App\Services\CardSettlementDocumentService;
use App\Traits\ApiResponse;
use App\Traits\FileResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Adjuntos de una liquidación de tarjeta (CON-02b, P-5 y Q-2), en card-settlements/{cardSettlement}/documents, con
 * scopeBindings: un adjunto de otra liquidación o dado de baja responde 404. Se listan en el detalle de la liquidación.
 * Las validaciones del archivo y del motivo de la baja son las de los adjuntos de las notas de crédito (FAC-03).
 */
class CardSettlementDocumentController extends Controller implements HasMiddleware
{
    use ApiResponse, FileResponse;

    public function __construct(
        protected CardSettlementDocumentService $documentService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:payment-settlements.confirm', only: ['store', 'destroy']),
            new Middleware('permission:payment-settlements.show', only: ['download']),
        ];
    }

    public function store(UploadCreditNoteDocumentRequest $request, CardSettlement $cardSettlement)
    {
        $document = $this->documentService->store($cardSettlement, $request->validated('file'), $request->validated(), $request->user());

        return $this->successResponse('Adjunto subido correctamente.', new CardSettlementDocumentResource($document), 201);
    }

    public function download(Request $request, CardSettlement $cardSettlement, CardSettlementDocument $document)
    {
        return $this->storedFileResponse($this->documentService->download($document, $request->user()));
    }

    public function destroy(DestroyCreditNoteDocumentRequest $request, CardSettlement $cardSettlement, CardSettlementDocument $document)
    {
        $this->documentService->delete($document, $request->validated('reason'), $request->user());

        return $this->successResponse('Adjunto dado de baja correctamente.', null, 200);
    }
}
