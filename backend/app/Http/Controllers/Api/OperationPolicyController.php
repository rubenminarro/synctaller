<?php

namespace App\Http\Controllers\Api;

use App\Enums\SensitiveOperation;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateOperationPolicyRequest;
use App\Services\OperationPolicyService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Políticas de autorización adicional por operación (SEG-04), en Configuración. Solo el administrador.
 */
class OperationPolicyController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected OperationPolicyService $policies
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:operation-policies.index', only: ['index']),
            new Middleware('permission:operation-policies.update', only: ['update']),
        ];
    }

    public function index()
    {
        return $this->successResponse(
            'Políticas de autorización obtenidas correctamente.',
            $this->policies->all(),
            200
        );
    }

    public function update(UpdateOperationPolicyRequest $request, string $operation)
    {
        $operation = SensitiveOperation::from($operation);
        $policy = $this->policies->update($operation, $request->validated(), $request->user());

        return $this->successResponse(
            'Política de autorización actualizada correctamente.',
            $this->policies->present($operation, $policy),
            200
        );
    }
}
