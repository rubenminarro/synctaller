<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCashRegisterRequest;
use App\Http\Requests\UpdateCashRegisterRequest;
use App\Http\Resources\CashRegisterResource;
use App\Models\CashRegister;
use App\Services\CashRegisterService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Cajas o puestos de cobro y sus usuarios autorizados (COB-01, reglas 6.41). Configurarlas es solo del administrador;
 * el cajero las consulta (matriz de permisos, "Fase 2A").
 */
class CashRegisterController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected CashRegisterService $cashRegisterService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:cash-registers.index', only: ['index']),
            new Middleware('permission:cash-registers.show', only: ['show']),
            new Middleware('permission:cash-registers.store', only: ['store']),
            new Middleware('permission:cash-registers.update', only: ['update']),
            new Middleware('permission:cash-registers.destroy', only: ['destroy']),
        ];
    }

    public function index()
    {
        $registers = CashRegister::query()
            ->with(['users' => fn ($query) => $query->orderBy('first_name')->orderBy('last_name')])
            ->orderBy('name')
            ->get();

        return $this->successResponse('Cajas obtenidas correctamente.', CashRegisterResource::collection($registers), 200);
    }

    public function show(CashRegister $cashRegister)
    {
        return $this->successResponse(
            'Caja obtenida correctamente.',
            new CashRegisterResource($this->cashRegisterService->load($cashRegister)),
            200
        );
    }

    public function store(StoreCashRegisterRequest $request)
    {
        return $this->successResponse(
            'Caja registrada correctamente.',
            new CashRegisterResource($this->cashRegisterService->create($request->validated())),
            201
        );
    }

    public function update(UpdateCashRegisterRequest $request, CashRegister $cashRegister)
    {
        return $this->successResponse(
            'Caja actualizada correctamente.',
            new CashRegisterResource($this->cashRegisterService->update($cashRegister, $request->validated())),
            200
        );
    }

    public function destroy(CashRegister $cashRegister)
    {
        $this->cashRegisterService->delete($cashRegister);

        return $this->successResponse('Caja eliminada correctamente.', null, 200);
    }
}
