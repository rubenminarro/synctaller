<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClientStatementRequest;
use App\Models\Insurer;
use App\Services\InsurerStatementService;
use App\Traits\ApiResponse;
use App\Traits\FileResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Estado de cuenta por aseguradora (ASE-01): JSON para la pantalla, `?format=csv` o `?format=pdf` para descargarlo. Con
 * la aseguradora eliminada, `404` (regla 7): su cliente conserva su estado de cuenta.
 */
class InsurerStatementController extends Controller implements HasMiddleware
{
    use ApiResponse, FileResponse;

    public function __construct(
        protected InsurerStatementService $statementService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:insurers.statement', only: ['show']),
        ];
    }

    public function show(ClientStatementRequest $request, Insurer $insurer)
    {
        $statement = $this->statementService->build($insurer, $request->from(), $request->to());

        return match ($request->input('format', 'json')) {
            'csv' => $this->fileResponse($this->statementService->csv($statement), 'text/csv; charset=UTF-8'),
            'pdf' => $this->fileResponse($this->statementService->pdf($statement), 'application/pdf'),
            default => $this->successResponse('Estado de cuenta obtenido correctamente.', $statement, 200),
        };
    }
}
