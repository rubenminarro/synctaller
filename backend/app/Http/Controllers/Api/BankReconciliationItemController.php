<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBankReconciliationItemsRequest;
use App\Http\Requests\StoreBankReconciliationUnregisteredLineRequest;
use App\Http\Resources\ShowBankReconciliationResource;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\BankReconciliationUnregisteredLine;
use App\Services\BankReconciliationService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Punteo de una conciliación abierta (CON-04, reglas 4 a 7): marcar y desmarcar movimientos del sistema y anotar o
 * quitar partidas del extracto sin registro. Rutas anidadas con scopeBindings: una marca o una partida de otra
 * conciliación responde 404. Cada respuesta trae la conciliación con sus totales recalculados (regla 8).
 */
class BankReconciliationItemController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected BankReconciliationService $reconciliationService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:bank-reconciliations.store'),
        ];
    }

    public function store(StoreBankReconciliationItemsRequest $request, BankReconciliation $bankReconciliation)
    {
        return $this->successResponse(
            'Movimientos marcados como conciliados.',
            new ShowBankReconciliationResource($this->reconciliationService->mark($bankReconciliation, $request->validated('movements'), $request->user())),
            200
        );
    }

    public function destroy(BankReconciliation $bankReconciliation, BankReconciliationItem $item)
    {
        return $this->successResponse(
            'Movimiento desmarcado: vuelve a estar sin conciliar.',
            new ShowBankReconciliationResource($this->reconciliationService->unmark($bankReconciliation, $item)),
            200
        );
    }

    public function storeUnregisteredLine(StoreBankReconciliationUnregisteredLineRequest $request, BankReconciliation $bankReconciliation)
    {
        return $this->successResponse(
            'Partida del extracto anotada.',
            new ShowBankReconciliationResource($this->reconciliationService->addUnregisteredLine($bankReconciliation, $request->validated(), $request->user())),
            201
        );
    }

    public function destroyUnregisteredLine(BankReconciliation $bankReconciliation, BankReconciliationUnregisteredLine $unregisteredLine)
    {
        return $this->successResponse(
            'Partida del extracto quitada.',
            new ShowBankReconciliationResource($this->reconciliationService->deleteUnregisteredLine($bankReconciliation, $unregisteredLine)),
            200
        );
    }
}
