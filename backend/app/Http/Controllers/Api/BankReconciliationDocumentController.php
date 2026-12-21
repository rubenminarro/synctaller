<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UploadBankReconciliationDocumentRequest;
use App\Http\Resources\BankReconciliationDocumentResource;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationDocument;
use App\Services\BankReconciliationDocumentService;
use App\Traits\ApiResponse;
use App\Traits\FileResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Extractos adjuntos a una conciliación (CON-04, P-8), en bank-reconciliations/{bankReconciliation}/documents, con
 * scopeBindings: un adjunto de otra conciliación responde 404. Se listan en el detalle de la conciliación.
 */
class BankReconciliationDocumentController extends Controller implements HasMiddleware
{
    use ApiResponse, FileResponse;

    public function __construct(
        protected BankReconciliationDocumentService $documentService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:bank-reconciliations.store', only: ['store']),
            new Middleware('permission:bank-reconciliations.index', only: ['download']),
        ];
    }

    public function store(UploadBankReconciliationDocumentRequest $request, BankReconciliation $bankReconciliation)
    {
        $document = $this->documentService->store($bankReconciliation, $request->validated('file'), $request->validated(), $request->user());

        return $this->successResponse('Extracto adjuntado correctamente.', new BankReconciliationDocumentResource($document), 201);
    }

    public function download(Request $request, BankReconciliation $bankReconciliation, BankReconciliationDocument $document)
    {
        return $this->storedFileResponse($this->documentService->download($document, $request->user()));
    }
}
