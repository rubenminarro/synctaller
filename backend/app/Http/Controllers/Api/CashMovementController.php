<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CancelInvoiceRequest;
use App\Http\Requests\StoreCashMovementRequest;
use App\Http\Resources\CashMovementResource;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Services\CashSessionService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Movimientos manuales de efectivo de una sesión de caja (COB-03, reglas 6.41): ingresos, egresos y retiros. Se anulan
 * con motivo (solo el administrador) mientras su sesión está abierta.
 */
class CashMovementController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected CashSessionService $cashSessionService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:cash-sessions.show', only: ['index']),
            new Middleware('permission:cash-movements.store', only: ['store']),
            new Middleware('permission:cash-movements.cancel', only: ['cancel']),
        ];
    }

    public function index(CashSession $cashSession)
    {
        return $this->successResponse(
            'Movimientos de caja obtenidos correctamente.',
            CashMovementResource::collection($cashSession->movements()->with(['creator', 'canceller'])->orderBy('id')->get()),
            200
        );
    }

    public function store(StoreCashMovementRequest $request, CashSession $cashSession)
    {
        return $this->successResponse(
            'Movimiento de caja registrado correctamente.',
            new CashMovementResource($this->cashSessionService->registerMovement($cashSession, $request->validated(), $request->user())),
            201
        );
    }

    /**
     * Motivo obligatorio y tipo de motivo opcional, como las demás anulaciones (SEG-03).
     */
    public function cancel(CancelInvoiceRequest $request, CashMovement $cashMovement)
    {
        return $this->successResponse(
            'Movimiento de caja anulado correctamente.',
            new CashMovementResource($this->cashSessionService->cancelMovement(
                $cashMovement,
                $request->validated('reason'),
                $request->user(),
                $request->reasonCode()
            )),
            200
        );
    }
}
