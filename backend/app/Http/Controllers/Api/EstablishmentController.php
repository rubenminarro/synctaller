<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreEstablishmentRequest;
use App\Http\Requests\UpdateEstablishmentRequest;
use App\Http\Resources\EstablishmentResource;
use App\Models\Establishment;
use App\Services\EstablishmentService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Establecimientos con dirección propia (FAC-08). Usan los permisos de los timbrados (decisión del usuario, P-4).
 */
class EstablishmentController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected EstablishmentService $establishmentService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:invoice-stamps.index', only: ['index']),
            new Middleware('permission:invoice-stamps.store', only: ['store']),
            new Middleware('permission:invoice-stamps.update', only: ['update']),
        ];
    }

    public function index()
    {
        return $this->successResponse(
            'Establecimientos obtenidos correctamente.',
            EstablishmentResource::collection(Establishment::query()->orderBy('code')->get()),
            200
        );
    }

    public function store(StoreEstablishmentRequest $request)
    {
        return $this->successResponse(
            'Establecimiento registrado correctamente.',
            new EstablishmentResource($this->establishmentService->create($request->validated())),
            201
        );
    }

    public function update(UpdateEstablishmentRequest $request, Establishment $establishment)
    {
        return $this->successResponse(
            'Establecimiento actualizado correctamente.',
            new EstablishmentResource($this->establishmentService->update($establishment, $request->validated())),
            200
        );
    }
}
