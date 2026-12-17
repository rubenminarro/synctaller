<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CloseCashSessionRequest;
use App\Http\Requests\IndexCashSessionRequest;
use App\Http\Requests\OpenCashSessionRequest;
use App\Http\Resources\CashSessionResource;
use App\Models\CashSession;
use App\Models\OperationApproval;
use App\Services\CashSessionService;
use App\Traits\ApiResponse;
use App\Traits\PendingApprovalResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Sesiones de caja: apertura, consulta y cierre con arqueo (COB-02 y COB-04, reglas 6.41). Operar exige además figurar
 * entre los autorizados de la caja, también para el administrador (`CashSessionService`).
 */
class CashSessionController extends Controller implements HasMiddleware
{
    use ApiResponse, PendingApprovalResponse;

    public function __construct(
        protected CashSessionService $cashSessionService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:cash-sessions.index', only: ['index']),
            new Middleware('permission:cash-sessions.show', only: ['show']),
            new Middleware('permission:cash-sessions.open', only: ['store']),
            new Middleware('permission:cash-sessions.close', only: ['close']),
        ];
    }

    public function index(IndexCashSessionRequest $request)
    {
        $sessions = CashSession::query()
            ->with(['register', 'opener', 'closer'])
            ->when($request->filled('cash_register_id'), fn ($q) => $q->where('cash_register_id', $request->cash_register_id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('user_id'), fn ($q) => $q->where(fn ($q) => $q
                ->where('opened_by', $request->user_id)
                ->orWhere('closed_by', $request->user_id)))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('opened_at', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('opened_at', '<=', $request->date_to))
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return $this->successResponse(
            'Sesiones de caja obtenidas correctamente.',
            CashSessionResource::collection($sessions->items()),
            200,
            [
                'pagination' => [
                    'total' => $sessions->total(),
                    'perPage' => $sessions->perPage(),
                    'currentPage' => $sessions->currentPage(),
                    'lastPage' => $sessions->lastPage(),
                ],
            ]
        );
    }

    /**
     * Las sesiones abiertas que el usuario puede operar, para el selector de caja del cobro y del pago (regla 10).
     * Sin permiso propio: cada uno ve solo las cajas en las que está autorizado. `meta.session_required` dice si el
     * taller exige una caja abierta para operar en efectivo (D-07a), para el aviso del formulario.
     */
    public function current(Request $request)
    {
        return $this->successResponse(
            'Cajas abiertas obtenidas correctamente.',
            CashSessionResource::collection($this->cashSessionService->available($request->user())),
            200,
            ['session_required' => (bool) config('cash.session_required')]
        );
    }

    public function show(CashSession $cashSession)
    {
        $session = $this->cashSessionService->load($cashSession);

        return $this->successResponse(
            'Sesión de caja obtenida correctamente.',
            (new CashSessionResource($session))->withSummary($this->cashSessionService->summary($session)),
            200
        );
    }

    public function store(OpenCashSessionRequest $request)
    {
        $session = $this->cashSessionService->open($request->validated(), $request->user());

        return $this->successResponse(
            'Caja abierta correctamente.',
            (new CashSessionResource($session))->withSummary($this->cashSessionService->summary($session)),
            201
        );
    }

    public function close(CloseCashSessionRequest $request, CashSession $cashSession)
    {
        $result = $this->cashSessionService->close($cashSession, $request->validated(), $request->user());

        if ($result instanceof OperationApproval) {
            return $this->pendingApprovalResponse(
                $result,
                'El cierre con diferencia quedó pendiente de aprobación: lo debe aprobar otro usuario. Mientras tanto la caja no admite operaciones.'
            );
        }

        return $this->successResponse(
            'Caja cerrada correctamente.',
            (new CashSessionResource($result))->withSummary($this->cashSessionService->summary($result)),
            200
        );
    }
}
