<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexInvoiceHistoryRequest;
use App\Models\Invoice;
use App\Services\InvoiceHistoryService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Historial de la factura (FAC-06): solo lectura, con su propio permiso (matriz de permisos, Fase 1).
 */
class InvoiceHistoryController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected InvoiceHistoryService $historyService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:invoices.history', only: ['index']),
        ];
    }

    public function index(IndexInvoiceHistoryRequest $request, Invoice $invoice)
    {
        $history = $this->historyService->history($invoice, (int) $request->validated('page', 1));

        return $this->successResponse(
            'Historial de la factura obtenido correctamente.',
            $history->items(),
            200,
            [
                'pagination' => [
                    'total' => $history->total(),
                    'perPage' => $history->perPage(),
                    'currentPage' => $history->currentPage(),
                    'lastPage' => $history->lastPage(),
                ],
            ]
        );
    }
}
