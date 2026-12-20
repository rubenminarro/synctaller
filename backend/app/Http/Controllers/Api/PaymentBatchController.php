<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentBatchStatus;
use App\Enums\PaymentSettlementStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\CancelCashPaymentRequest;
use App\Http\Requests\IndexPaymentBatchRequest;
use App\Http\Requests\PreviewPaymentBatchRequest;
use App\Http\Requests\StorePaymentBatchRequest;
use App\Http\Resources\PaymentBatchResource;
use App\Http\Resources\ShowPaymentBatchResource;
use App\Models\OperationApproval;
use App\Models\PaymentBatch;
use App\Services\PaymentBatchService;
use App\Traits\ApiResponse;
use App\Traits\PendingApprovalResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Lotes de pago (CON-03, reglas 6.50, docs/diseno-con-03.md). Administrador y cajero consultan y registran; anular es
 * solo del administrador (SEG-02; matriz de permisos, "Fase 3").
 */
class PaymentBatchController extends Controller implements HasMiddleware
{
    use ApiResponse, PendingApprovalResponse;

    public function __construct(
        protected PaymentBatchService $batchService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:payment-batches.index', only: ['index']),
            new Middleware('permission:payment-batches.show', only: ['show']),
            new Middleware('permission:payment-batches.store', only: ['store', 'preview']),
            new Middleware('permission:payment-batches.cancel', only: ['cancel']),
        ];
    }

    public function index(IndexPaymentBatchRequest $request)
    {
        $search = trim((string) $request->input('search', ''));
        $settlement = $request->input('settlement_status');

        $batches = PaymentBatch::query()
            ->with(['client', 'settlement.bankAccount', 'creator', 'canceller', 'pendingApproval.requester'])
            ->withCount('payments')
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s
                ->where('code', 'like', "%{$search}%")
                ->orWhere('reference', 'like', "%{$search}%")
                ->orWhereHas('client', fn ($c) => $c->where('business_name', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('document_number', 'like', "%{$search}%"))))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->integer('client_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('method'), fn ($q) => $q->where('method', $request->input('method')))
            // Pendiente (regla 12): registrado y sin acreditación vigente; el más antiguo primero, como los cobros.
            ->when($settlement === 'pending', fn ($q) => $q->where('status', PaymentBatchStatus::REGISTERED)
                ->whereDoesntHave('settlements', fn (Builder $s) => $s->open()))
            ->when($settlement !== null && $settlement !== 'pending', fn ($q) => $q
                ->whereHas('settlements', fn (Builder $s) => $s->where('status', PaymentSettlementStatus::from($settlement))))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('batch_date', '>=', $request->input('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('batch_date', '<=', $request->input('date_to')))
            ->when($settlement === 'pending', fn ($q) => $q->orderBy('batch_date')->orderBy('id'), fn ($q) => $q->orderByDesc('id'))
            ->paginate($request->input('per_page', 10));

        return $this->successResponse(
            'Lotes de pago obtenidos correctamente.',
            PaymentBatchResource::collection($batches->items()),
            200,
            [
                'pagination' => [
                    'total' => $batches->total(),
                    'perPage' => $batches->perPage(),
                    'currentPage' => $batches->currentPage(),
                    'lastPage' => $batches->lastPage(),
                ],
            ]
        );
    }

    public function show(PaymentBatch $paymentBatch)
    {
        return $this->successResponse(
            'Lote de pago obtenido correctamente.',
            new ShowPaymentBatchResource($this->batchService->load($paymentBatch)),
            200
        );
    }

    /**
     * Imputación por factura sin guardar (regla 6): la pantalla la muestra en lugar de calcularla.
     */
    public function preview(PreviewPaymentBatchRequest $request)
    {
        return $this->successResponse(
            'Vista previa del lote calculada correctamente.',
            $this->batchService->preview($request->validated()),
            200
        );
    }

    public function store(StorePaymentBatchRequest $request)
    {
        return $this->successResponse(
            'Lote de pago registrado correctamente.',
            new ShowPaymentBatchResource($this->batchService->register($request->validated(), $request->user())),
            201
        );
    }

    public function cancel(CancelCashPaymentRequest $request, PaymentBatch $paymentBatch)
    {
        $result = $this->batchService->cancel(
            $paymentBatch,
            $request->validated('reason'),
            $request->user(),
            $request->reasonCode(),
            cashSessionId: $request->cashSessionId()
        );

        if ($result instanceof OperationApproval) {
            return $this->pendingApprovalResponse($result);
        }

        return $this->successResponse(
            'Lote anulado: sus cobros y retenciones quedaron anulados.',
            new ShowPaymentBatchResource($result),
            200
        );
    }
}
