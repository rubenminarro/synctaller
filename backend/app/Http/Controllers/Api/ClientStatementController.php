<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClientStatementRequest;
use App\Models\Client;
use App\Services\ClientStatementService;
use App\Traits\ApiResponse;
use App\Traits\FileResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Estado de cuenta del cliente (COB-05): JSON para la pantalla, `?format=csv` o `?format=pdf` para descargarlo.
 */
class ClientStatementController extends Controller implements HasMiddleware
{
    use ApiResponse, FileResponse;

    public function __construct(
        protected ClientStatementService $statementService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:clients.statement', only: ['show']),
        ];
    }

    public function show(ClientStatementRequest $request, Client $client)
    {
        $statement = $this->statementService->build($client, $request->from(), $request->to());

        return match ($request->input('format', 'json')) {
            'csv' => $this->fileResponse($this->statementService->csv($statement), 'text/csv; charset=UTF-8'),
            'pdf' => $this->fileResponse($this->statementService->pdf($statement), 'application/pdf'),
            default => $this->successResponse('Estado de cuenta obtenido correctamente.', $statement, 200),
        };
    }
}
