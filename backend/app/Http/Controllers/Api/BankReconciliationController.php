<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CancelInvoiceRequest;
use App\Http\Requests\IndexBankReconciliationRequest;
use App\Http\Requests\IndexReconciliationMovementsRequest;
use App\Http\Requests\StoreBankReconciliationRequest;
use App\Http\Requests\UpdateBankReconciliationRequest;
use App\Http\Resources\BankReconciliationResource;
use App\Http\Resources\ShowBankReconciliationResource;
use App\Models\BankReconciliation;
use App\Services\BankReconciliationService;
use App\Traits\ApiResponse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Conciliación manual contra el extracto (CON-04, reglas 6.51, docs/diseno-con-04.md). Administrador y cajero consultan,
 * abren, puntean y cierran; anular es solo del administrador (regla 12). El detalle no tiene permiso propio: lo cubre
 * `.index` (la matriz no prevé `.show`).
 */
class BankReconciliationController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected BankReconciliationService $reconciliationService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:bank-reconciliations.index', only: ['index', 'show', 'movements']),
            new Middleware('permission:bank-reconciliations.store', only: ['store', 'update', 'close']),
            new Middleware('permission:bank-reconciliations.cancel', only: ['cancel']),
        ];
    }

    public function index(IndexBankReconciliationRequest $request)
    {
        $reconciliations = BankReconciliation::query()
            ->with(['bankAccount', 'creator', 'closer', 'canceller'])
            ->when($request->filled('bank_account_id'), fn ($q) => $q->where('bank_account_id', $request->integer('bank_account_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('period_end', '>=', $request->input('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('period_start', '<=', $request->input('date_to')))
            ->orderByDesc('period_start')
            ->orderByDesc('id')
            ->paginate($request->input('per_page', 10));

        return $this->successResponse(
            'Conciliaciones obtenidas correctamente.',
            BankReconciliationResource::collection($reconciliations->items()),
            200,
            ['pagination' => self::pagination($reconciliations)]
        );
    }

    public function show(BankReconciliation $bankReconciliation)
    {
        return $this->successResponse(
            'Conciliación obtenida correctamente.',
            new ShowBankReconciliationResource($this->reconciliationService->load($bankReconciliation)),
            200
        );
    }

    /**
     * Movimientos del sistema candidatos (regla 4): los marcados en esta conciliación y los sin conciliar de la cuenta
     * hasta el fin del período, con su marca si la tienen y si son de un período anterior.
     */
    public function movements(IndexReconciliationMovementsRequest $request, BankReconciliation $bankReconciliation)
    {
        $page = $this->reconciliationService->candidates($bankReconciliation, (int) $request->input('per_page', 50));

        return $this->successResponse('Movimientos obtenidos correctamente.', $page->items(), 200, ['pagination' => self::pagination($page)]);
    }

    public function store(StoreBankReconciliationRequest $request)
    {
        return $this->successResponse(
            'Conciliación abierta: marque los movimientos que encuentre en el extracto.',
            new ShowBankReconciliationResource($this->reconciliationService->create($request->validated(), $request->user())),
            201
        );
    }

    public function update(UpdateBankReconciliationRequest $request, BankReconciliation $bankReconciliation)
    {
        return $this->successResponse(
            'Conciliación actualizada correctamente.',
            new ShowBankReconciliationResource($this->reconciliationService->update($bankReconciliation, $request->validated())),
            200
        );
    }

    public function close(Request $request, BankReconciliation $bankReconciliation)
    {
        return $this->successResponse(
            'Conciliación cerrada: queda en el historial y no admite cambios.',
            new ShowBankReconciliationResource($this->reconciliationService->close($bankReconciliation, $request->user())),
            200
        );
    }

    public function cancel(CancelInvoiceRequest $request, BankReconciliation $bankReconciliation)
    {
        return $this->successResponse(
            'Conciliación anulada: sus movimientos vuelven a estar sin conciliar.',
            new ShowBankReconciliationResource($this->reconciliationService->cancel(
                $bankReconciliation,
                $request->validated('reason'),
                $request->user(),
                $request->reasonCode()
            )),
            200
        );
    }

    /**
     * @return array{total: int, perPage: int, currentPage: int, lastPage: int}
     */
    private static function pagination(LengthAwarePaginator $page): array
    {
        return [
            'total' => $page->total(),
            'perPage' => $page->perPage(),
            'currentPage' => $page->currentPage(),
            'lastPage' => $page->lastPage(),
        ];
    }
}
