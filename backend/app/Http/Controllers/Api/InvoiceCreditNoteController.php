<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CancelPaymentRequest;
use App\Http\Requests\StoreCreditNoteRequest;
use App\Http\Resources\InvoiceCreditNoteResource;
use App\Models\Invoice;
use App\Models\InvoiceCreditNote;
use App\Models\OperationApproval;
use App\Services\CreditNoteService;
use App\Traits\ApiResponse;
use App\Traits\PendingApprovalResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Notas de crédito emitidas fuera del sistema (P10), en
 * invoices/{invoice}/credit-notes (scopeBindings). Se consultan con el permiso
 * de ver facturas; registrarlas y anularlas es del cajero.
 */
class InvoiceCreditNoteController extends Controller implements HasMiddleware
{
    use ApiResponse, PendingApprovalResponse;

    public function __construct(
        protected CreditNoteService $creditNoteService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:invoices.show', only: ['index', 'show']),
            new Middleware('permission:invoice-credit-notes.store', only: ['store']),
            new Middleware('permission:invoice-credit-notes.cancel', only: ['cancel']),
            new Middleware('permission:invoice-credit-notes.verify', only: ['verify']),
        ];
    }

    /**
     * FAC-03: el administrador comparó la nota con el documento emitido (exige un adjunto).
     */
    public function verify(Request $request, Invoice $invoice, InvoiceCreditNote $creditNote)
    {
        return $this->successResponse(
            'Nota de crédito verificada correctamente.',
            new InvoiceCreditNoteResource($this->creditNoteService->verify($creditNote, $request->user())),
            200
        );
    }

    public function index(Invoice $invoice)
    {
        return $this->successResponse(
            'Notas de crédito obtenidas correctamente.',
            InvoiceCreditNoteResource::collection($invoice->creditNotes()->with(CreditNoteService::RELATIONS)->get()),
            200
        );
    }

    public function store(StoreCreditNoteRequest $request, Invoice $invoice)
    {
        return $this->successResponse(
            'Nota de crédito registrada correctamente.',
            new InvoiceCreditNoteResource($this->creditNoteService->register($invoice, $request->validated(), $request->user())),
            201
        );
    }

    public function show(Invoice $invoice, InvoiceCreditNote $creditNote)
    {
        return $this->successResponse(
            'Nota de crédito obtenida correctamente.',
            new InvoiceCreditNoteResource($this->creditNoteService->load($creditNote)),
            200
        );
    }

    public function cancel(CancelPaymentRequest $request, Invoice $invoice, InvoiceCreditNote $creditNote)
    {
        $creditNote = $this->creditNoteService->cancel($creditNote, $request->validated()['reason'], $request->user(), $request->reasonCode());

        if ($creditNote instanceof OperationApproval) {
            return $this->pendingApprovalResponse($creditNote);
        }

        return $this->successResponse(
            'Nota de crédito anulada correctamente.',
            new InvoiceCreditNoteResource($creditNote),
            200
        );
    }
}
