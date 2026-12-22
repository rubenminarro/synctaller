<?php

namespace App\Http\Controllers\Api;

use App\Enums\ClientCreditState;
use App\Enums\ClientCreditStatus;
use App\Enums\ClientRefundStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApplyClientCreditRequest;
use App\Http\Requests\CancelCashPaymentRequest;
use App\Http\Requests\CancelInvoiceRequest;
use App\Http\Requests\IndexClientCreditRequest;
use App\Http\Requests\RefundClientCreditRequest;
use App\Http\Requests\WriteOffClientCreditRequest;
use App\Http\Resources\ClientCreditApplicationResource;
use App\Http\Resources\ClientCreditResource;
use App\Http\Resources\ClientRefundResource;
use App\Http\Resources\ShowClientCreditResource;
use App\Models\ClientCredit;
use App\Models\ClientCreditApplication;
use App\Models\ClientRefund;
use App\Models\OperationApproval;
use App\Services\ClientCreditService;
use App\Services\DocumentPdfService;
use App\Traits\ApiResponse;
use App\Traits\FileResponse;
use App\Traits\PendingApprovalResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Saldos a favor del cliente, sus aplicaciones y sus devoluciones (COB-07 y COB-09, reglas 6.53,
 * docs/diseno-cob-saldos.md). Administrador y cajero consultan, aplican y devuelven; anular aplicaciones y devoluciones
 * y dar de baja es solo del administrador (SEG-02; matriz de permisos, "Fase 2B").
 */
class ClientCreditController extends Controller implements HasMiddleware
{
    use ApiResponse, FileResponse, PendingApprovalResponse;

    public function __construct(
        protected ClientCreditService $creditService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:client-credits.index', only: ['index']),
            new Middleware('permission:client-credits.show', only: ['show', 'refundPdf']),
            new Middleware('permission:client-credits.apply', only: ['apply']),
            new Middleware('permission:client-credits.refund', only: ['refund']),
            new Middleware('permission:client-credits.cancel', only: ['writeOff', 'cancelApplication', 'cancelRefund']),
        ];
    }

    public function index(IndexClientCreditRequest $request)
    {
        $search = trim((string) $request->input('search', ''));
        $state = $request->enum('state', ClientCreditState::class);

        $credits = ClientCredit::query()
            ->with(['client', 'creditNote', 'sourceInvoice', 'paymentBatch', 'creator', 'canceller', 'writer', 'pendingApproval.requester'])
            ->withSum(['applications as applied_total' => fn ($q) => $q->registered()], 'amount')
            ->withSum(['refunds as refunded_total' => fn ($q) => $q->whereIn('status', ClientRefundStatus::holding())], 'amount')
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s
                ->where('code', 'like', "%{$search}%")
                ->orWhereHas('client', fn ($c) => $c->where('business_name', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('document_number', 'like', "%{$search}%"))))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->integer('client_id')))
            ->when($request->filled('origin'), fn ($q) => $q->where('origin', $request->input('origin')))
            ->when($state === ClientCreditState::CANCELLED, fn ($q) => $q->where('status', ClientCreditStatus::CANCELLED))
            ->when($state === ClientCreditState::AVAILABLE, fn ($q) => $this->whereAvailable($q, '>'))
            ->when($state === ClientCreditState::USED, fn ($q) => $this->whereAvailable($q, '<='))
            // Regla 16: los que tienen disponible desde hace más de N días.
            ->when($request->filled('min_age_days'), fn ($q) => $this->whereAvailable($q, '>')
                ->whereDate('credit_date', '<=', today()->subDays($request->integer('min_age_days'))->toDateString()))
            ->when($state === ClientCreditState::AVAILABLE || $request->filled('min_age_days'),
                fn ($q) => $q->orderBy('credit_date')->orderBy('id'),
                fn ($q) => $q->orderByDesc('id'))
            ->paginate($request->input('per_page', 10));

        return $this->successResponse(
            'Saldos a favor obtenidos correctamente.',
            ClientCreditResource::collection($credits->items()),
            200,
            [
                'pagination' => [
                    'total' => $credits->total(),
                    'perPage' => $credits->perPage(),
                    'currentPage' => $credits->currentPage(),
                    'lastPage' => $credits->lastPage(),
                ],
            ]
        );
    }

    public function show(ClientCredit $clientCredit)
    {
        return $this->successResponse(
            'Saldo a favor obtenido correctamente.',
            new ShowClientCreditResource($this->creditService->load($clientCredit)),
            200
        );
    }

    public function apply(ApplyClientCreditRequest $request, ClientCredit $clientCredit)
    {
        $application = $this->creditService->apply($clientCredit, $request->validated(), $request->user());

        return $this->successResponse(
            "Saldo a favor aplicado a la factura {$application->invoice?->number}.",
            new ClientCreditApplicationResource($application),
            201
        );
    }

    public function cancelApplication(CancelInvoiceRequest $request, ClientCreditApplication $clientCreditApplication)
    {
        $application = $this->creditService->cancelApplication(
            $clientCreditApplication,
            $request->validated('reason'),
            $request->user(),
            $request->reasonCode()
        );

        return $this->successResponse(
            'Aplicación anulada: el importe volvió al saldo a favor y a la factura.',
            new ClientCreditApplicationResource($application),
            200
        );
    }

    public function refund(RefundClientCreditRequest $request, ClientCredit $clientCredit)
    {
        $result = $this->creditService->refund($clientCredit, $request->validated(), $request->user());

        if ($result instanceof OperationApproval) {
            return $this->pendingApprovalResponse($result, 'La devolución quedó pendiente de aprobación: la debe aprobar otro usuario.');
        }

        return $this->successResponse(
            "Devolución {$result->code} registrada.",
            new ClientRefundResource($result),
            201
        );
    }

    public function cancelRefund(CancelCashPaymentRequest $request, ClientRefund $clientRefund)
    {
        $refund = $this->creditService->cancelRefund(
            $clientRefund,
            $request->validated('reason'),
            $request->user(),
            $request->reasonCode(),
            $request->cashSessionId()
        );

        return $this->successResponse(
            'Devolución anulada: el importe volvió al saldo a favor.',
            new ClientRefundResource($refund),
            200
        );
    }

    public function refundPdf(ClientRefund $clientRefund, DocumentPdfService $documentPdfService)
    {
        return $this->fileResponse($documentPdfService->clientRefund($clientRefund), 'application/pdf');
    }

    public function writeOff(WriteOffClientCreditRequest $request, ClientCredit $clientCredit)
    {
        $result = $this->creditService->writeOff($clientCredit, $request->validated('reason'), $request->user());

        if ($result instanceof OperationApproval) {
            return $this->pendingApprovalResponse($result, 'La baja quedó pendiente de aprobación: la debe aprobar otro usuario.');
        }

        return $this->successResponse(
            "Saldo a favor {$result->code} dado de baja.",
            new ShowClientCreditResource($result),
            200
        );
    }

    /**
     * Disponible (regla 5) comparado con cero, en la consulta: importe − dado de baja − aplicaciones vigentes −
     * devoluciones registradas o en aprobación. Solo los vigentes.
     */
    private function whereAvailable(Builder $query, string $operator): Builder
    {
        $applied = "(select coalesce(sum(a.amount), 0) from client_credit_applications a where a.client_credit_id = client_credits.id and a.status = 'registered')";
        $refunded = "(select coalesce(sum(r.amount), 0) from client_refunds r where r.client_credit_id = client_credits.id and r.status in ('awaiting_approval', 'registered'))";

        return $query
            ->where('status', ClientCreditStatus::REGISTERED)
            ->whereRaw("(amount - written_off_amount - {$applied} - {$refunded}) {$operator} 0");
    }
}
