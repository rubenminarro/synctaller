<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexAdvanceInvoiceRequest;
use App\Http\Requests\StoreAdvanceInvoiceRequest;
use App\Http\Resources\AdvanceInvoiceResource;
use App\Http\Resources\ShowInvoiceResource;
use App\Models\Invoice;
use App\Models\WorkOrder;
use App\Services\AdvanceInvoiceService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Facturas de anticipo de la OT (COB-08, reglas 6.54). Después de generarse siguen el circuito de cualquier factura
 * (`InvoiceController`): editar el borrador, emitir, cobrar, anular y notas de crédito.
 */
class AdvanceInvoiceController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(protected AdvanceInvoiceService $advances) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:invoices.index', only: ['index']),
            new Middleware('permission:invoices.store', only: ['store']),
        ];
    }

    public function index(IndexAdvanceInvoiceRequest $request)
    {
        $advances = $this->advances->listQuery($request->validated())
            ->tap(fn ($q) => Invoice::balanceSums($q))
            ->paginate($request->per_page ?? 10);

        return $this->successResponse(
            'Facturas de anticipo obtenidas correctamente.',
            AdvanceInvoiceResource::collection($advances->items()),
            200,
            [
                'pagination' => [
                    'total' => $advances->total(),
                    'perPage' => $advances->perPage(),
                    'currentPage' => $advances->currentPage(),
                    'lastPage' => $advances->lastPage(),
                ],
            ]
        );
    }

    public function store(StoreAdvanceInvoiceRequest $request, WorkOrder $workOrder)
    {
        $invoice = $this->advances->create($workOrder, $request->validated(), $request->user());

        return $this->successResponse(
            'Factura de anticipo generada en borrador correctamente.',
            new ShowInvoiceResource($invoice->refresh()->load(['items', 'workOrder', 'stamp'])),
            201
        );
    }
}
