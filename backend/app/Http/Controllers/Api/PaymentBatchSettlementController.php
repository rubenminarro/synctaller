<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CancelInvoiceRequest;
use App\Http\Requests\ConfirmPaymentSettlementRequest;
use App\Http\Requests\RejectPaymentSettlementRequest;
use App\Http\Resources\PaymentBatchSettlementResource;
use App\Models\OperationApproval;
use App\Models\PaymentBatch;
use App\Models\PaymentBatchSettlement;
use App\Services\PaymentBatchSettlementService;
use App\Traits\ApiResponse;
use App\Traits\PendingApprovalResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Acreditación de los lotes de pago (CON-03, reglas 11 a 13 del diseño). Usa los permisos de la acreditación de los
 * cobros (CON-02a): administrador y cajero confirman y rechazan; anular es solo del administrador.
 */
class PaymentBatchSettlementController extends Controller implements HasMiddleware
{
    use ApiResponse, PendingApprovalResponse;

    public function __construct(
        protected PaymentBatchSettlementService $settlementService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:payment-settlements.confirm', only: ['confirm']),
            new Middleware('permission:payment-settlements.reject', only: ['reject']),
            new Middleware('permission:payment-settlements.cancel', only: ['cancel']),
        ];
    }

    public function confirm(ConfirmPaymentSettlementRequest $request, PaymentBatch $paymentBatch)
    {
        $result = $this->settlementService->confirm($paymentBatch, $request->validated(), $request->user());

        if ($result instanceof OperationApproval) {
            return $this->pendingApprovalResponse(
                $result,
                'La acreditación del lote con diferencia quedó pendiente de aprobación: la debe aprobar otro usuario. Mientras tanto el lote no se puede acreditar de nuevo.'
            );
        }

        return $this->successResponse('Acreditación del lote registrada: sus cobros quedaron acreditados.', new PaymentBatchSettlementResource($result), 201);
    }

    public function reject(RejectPaymentSettlementRequest $request, PaymentBatch $paymentBatch)
    {
        return $this->successResponse(
            'Rechazo registrado: el lote sigue registrado hasta que el administrador lo anule.',
            new PaymentBatchSettlementResource($this->settlementService->reject($paymentBatch, $request->validated('reason'), $request->user())),
            201
        );
    }

    public function cancel(CancelInvoiceRequest $request, PaymentBatchSettlement $paymentBatchSettlement)
    {
        return $this->successResponse(
            'Acreditación del lote anulada: el lote vuelve a estar pendiente de acreditar.',
            new PaymentBatchSettlementResource($this->settlementService->cancel(
                $paymentBatchSettlement,
                $request->validated('reason'),
                $request->user(),
                $request->reasonCode()
            )),
            200
        );
    }
}
