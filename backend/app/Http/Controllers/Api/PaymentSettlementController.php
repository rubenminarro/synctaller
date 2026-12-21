<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CancelInvoiceRequest;
use App\Http\Requests\ConfirmPaymentSettlementRequest;
use App\Http\Requests\IndexPaymentSettlementRequest;
use App\Http\Requests\RejectPaymentSettlementRequest;
use App\Http\Resources\PaymentSettlementResource;
use App\Http\Resources\PendingSettlementPaymentResource;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Models\PaymentSettlement;
use App\Services\PaymentSettlementService;
use App\Traits\ApiResponse;
use App\Traits\PendingApprovalResponse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Acreditación de los cobros (CON-02a, reglas 6.49, docs/diseno-con-02.md). Administrador y cajero consultan, confirman
 * y rechazan; anular es solo del administrador (matriz de permisos, "Fase 3"; P-4).
 */
class PaymentSettlementController extends Controller implements HasMiddleware
{
    use ApiResponse, PendingApprovalResponse;

    public function __construct(
        protected PaymentSettlementService $settlementService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:payment-settlements.index', only: ['pending', 'index']),
            new Middleware('permission:payment-settlements.show', only: ['show']),
            new Middleware('permission:payment-settlements.confirm', only: ['confirm']),
            new Middleware('permission:payment-settlements.reject', only: ['reject']),
            new Middleware('permission:payment-settlements.cancel', only: ['cancel']),
        ];
    }

    /**
     * Cobros pendientes de acreditar (regla 2), los más antiguos primero. Los cobros de un lote de pago no figuran: el
     * lote es una fila propia de la bandeja, en `payment-batches?settlement_status=pending` (CON-03, regla 12).
     */
    public function pending(IndexPaymentSettlementRequest $request)
    {
        $payments = Payment::query()
            ->pendingSettlement()
            ->whereNull('payment_batch_id')
            ->with(['invoice', 'cashSession.register', 'cancelCashSession.register'])
            ->when($request->filled('method'), fn ($q) => $q->where('method', $request->input('method')))
            ->when($request->filled('search'), fn ($q) => $this->searchPayments($q, trim($request->input('search'))))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('payment_date', '>=', $request->input('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('payment_date', '<=', $request->input('date_to')))
            ->orderBy('payment_date')
            ->orderBy('id')
            ->paginate($request->input('per_page', 10));

        return $this->paginated('Cobros pendientes de acreditar obtenidos correctamente.', PendingSettlementPaymentResource::collection($payments->items()), $payments);
    }

    public function index(IndexPaymentSettlementRequest $request)
    {
        $settlements = PaymentSettlement::query()
            ->with(['payment.invoice', 'bankAccount', 'cardSettlement.processor', 'creator', 'canceller', 'pendingApproval.requester', 'reconciliationItem.reconciliation.bankAccount'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('bank_account_id'), fn ($q) => $q->where('bank_account_id', $request->integer('bank_account_id')))
            ->when($request->filled('method'), fn ($q) => $q->whereHas('payment', fn ($p) => $p->where('method', $request->input('method'))))
            ->when($request->filled('search'), fn ($q) => $q->whereHas('payment', fn ($p) => $this->searchPayments($p, trim($request->input('search')))))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('credited_on', '>=', $request->input('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('credited_on', '<=', $request->input('date_to')))
            ->orderByDesc('id')
            ->paginate($request->input('per_page', 10));

        return $this->paginated('Acreditaciones obtenidas correctamente.', PaymentSettlementResource::collection($settlements->items()), $settlements);
    }

    public function show(PaymentSettlement $paymentSettlement)
    {
        return $this->successResponse(
            'Acreditación obtenida correctamente.',
            new PaymentSettlementResource($this->settlementService->load($paymentSettlement)),
            200
        );
    }

    public function confirm(ConfirmPaymentSettlementRequest $request, Payment $payment)
    {
        $result = $this->settlementService->confirm($payment, $request->validated(), $request->user());

        if ($result instanceof OperationApproval) {
            return $this->pendingApprovalResponse(
                $result,
                'La acreditación con diferencia quedó pendiente de aprobación: la debe aprobar otro usuario. Mientras tanto el cobro no se puede acreditar de nuevo.'
            );
        }

        return $this->successResponse('Acreditación registrada correctamente.', new PaymentSettlementResource($result), 201);
    }

    public function reject(RejectPaymentSettlementRequest $request, Payment $payment)
    {
        return $this->successResponse(
            'Rechazo registrado: el cobro sigue registrado hasta que el administrador lo anule.',
            new PaymentSettlementResource($this->settlementService->reject($payment, $request->validated('reason'), $request->user())),
            201
        );
    }

    public function cancel(CancelInvoiceRequest $request, PaymentSettlement $paymentSettlement)
    {
        return $this->successResponse(
            'Acreditación anulada: el cobro vuelve a estar pendiente de acreditar.',
            new PaymentSettlementResource($this->settlementService->cancel(
                $paymentSettlement,
                $request->validated('reason'),
                $request->user(),
                $request->reasonCode()
            )),
            200
        );
    }

    /**
     * Número de factura o de recibo, cliente o referencia.
     */
    private function searchPayments(Builder $query, string $search): Builder
    {
        return $query->where(fn ($q) => $q
            ->where('receipt_number', 'like', "%{$search}%")
            ->orWhere('reference', 'like', "%{$search}%")
            ->orWhereHas('invoice', fn ($i) => $i->where('number', 'like', "%{$search}%")
                ->orWhere('customer_name', 'like', "%{$search}%")));
    }

    private function paginated(string $message, mixed $data, LengthAwarePaginator $page)
    {
        return $this->successResponse($message, $data, 200, [
            'pagination' => [
                'total' => $page->total(),
                'perPage' => $page->perPage(),
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
            ],
        ]);
    }
}
