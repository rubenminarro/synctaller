<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CancelInvoiceRequest;
use App\Http\Requests\IndexCardSettlementRequest;
use App\Http\Requests\PreviewCardSettlementRequest;
use App\Http\Requests\StoreCardSettlementRequest;
use App\Http\Resources\CardSettlementResource;
use App\Http\Resources\ShowCardSettlementResource;
use App\Models\CardSettlement;
use App\Models\OperationApproval;
use App\Services\CardSettlementService;
use App\Traits\ApiResponse;
use App\Traits\PendingApprovalResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Liquidaciones de tarjeta de las procesadoras (CON-02b, reglas 6.49, reglas 9 a 12 del diseño de CON-02). Usan los
 * permisos de la acreditación: administrador y cajero consultan y registran; anular es solo del administrador (P-4).
 */
class CardSettlementController extends Controller implements HasMiddleware
{
    use ApiResponse, PendingApprovalResponse;

    public function __construct(
        protected CardSettlementService $settlementService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:payment-settlements.index', only: ['index']),
            new Middleware('permission:payment-settlements.show', only: ['show']),
            new Middleware('permission:payment-settlements.confirm', only: ['store', 'preview']),
            new Middleware('permission:payment-settlements.cancel', only: ['cancel']),
        ];
    }

    public function index(IndexCardSettlementRequest $request)
    {
        $search = trim((string) $request->input('search', ''));

        $settlements = CardSettlement::query()
            ->with(['processor', 'bankAccount', 'creator', 'canceller', 'pendingApproval.requester', 'reconciliationItem.reconciliation.bankAccount'])
            ->withCount('lines')
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s
                ->where('document_number', 'like', "%{$search}%")
                ->orWhereHas('processor', fn ($p) => $p->where('name', 'like', "%{$search}%"))))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('card_processor_id'), fn ($q) => $q->where('card_processor_id', $request->integer('card_processor_id')))
            ->when($request->filled('bank_account_id'), fn ($q) => $q->where('bank_account_id', $request->integer('bank_account_id')))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('credited_on', '>=', $request->input('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('credited_on', '<=', $request->input('date_to')))
            ->orderByDesc('id')
            ->paginate($request->input('per_page', 10));

        return $this->successResponse(
            'Liquidaciones de tarjeta obtenidas correctamente.',
            CardSettlementResource::collection($settlements->items()),
            200,
            [
                'pagination' => [
                    'total' => $settlements->total(),
                    'perPage' => $settlements->perPage(),
                    'currentPage' => $settlements->currentPage(),
                    'lastPage' => $settlements->lastPage(),
                ],
            ]
        );
    }

    public function show(CardSettlement $cardSettlement)
    {
        return $this->successResponse(
            'Liquidación de tarjeta obtenida correctamente.',
            new ShowCardSettlementResource($this->settlementService->load($cardSettlement)),
            200
        );
    }

    /**
     * Totales y neto esperado sin guardar (P-7): el formulario los muestra en lugar de calcularlos.
     */
    public function preview(PreviewCardSettlementRequest $request)
    {
        return $this->successResponse(
            'Totales de la liquidación calculados correctamente.',
            $this->settlementService->preview($request->validated()),
            200
        );
    }

    public function store(StoreCardSettlementRequest $request)
    {
        $result = $this->settlementService->register($request->validated(), $request->user());

        if ($result instanceof OperationApproval) {
            return $this->pendingApprovalResponse(
                $result,
                'La liquidación con diferencia quedó pendiente de aprobación: la debe aprobar otro usuario. Mientras tanto sus cobros no se pueden acreditar de nuevo.'
            );
        }

        return $this->successResponse('Liquidación registrada: sus cobros quedaron acreditados.', new ShowCardSettlementResource($result), 201);
    }

    public function cancel(CancelInvoiceRequest $request, CardSettlement $cardSettlement)
    {
        return $this->successResponse(
            'Liquidación anulada: sus cobros vuelven a estar pendientes de acreditar.',
            new ShowCardSettlementResource($this->settlementService->cancel(
                $cardSettlement,
                $request->validated('reason'),
                $request->user(),
                $request->reasonCode()
            )),
            200
        );
    }
}
