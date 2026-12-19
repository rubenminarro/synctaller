<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexCardProcessorRequest;
use App\Http\Requests\StoreCardProcessorRequest;
use App\Http\Requests\UpdateCardProcessorRequest;
use App\Http\Resources\CardProcessorResource;
use App\Models\CardProcessor;
use App\Services\CardProcessorService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Procesadoras de tarjeta (CON-02b, regla 8 del diseño de CON-02). Configurarlas es solo del administrador; el cajero
 * las consulta (P-3).
 */
class CardProcessorController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected CardProcessorService $processorService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:card-processors.index', only: ['index']),
            new Middleware('permission:card-processors.show', only: ['show']),
            new Middleware('permission:card-processors.store', only: ['store']),
            new Middleware('permission:card-processors.update', only: ['update']),
            new Middleware('permission:card-processors.destroy', only: ['destroy']),
        ];
    }

    public function index(IndexCardProcessorRequest $request)
    {
        $search = trim((string) $request->input('search', ''));

        $processors = CardProcessor::query()
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('tax_id', 'like', "%{$search}%")))
            ->when($request->filled('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->paginate($request->per_page ?? 10);

        return $this->successResponse(
            'Procesadoras obtenidas correctamente.',
            CardProcessorResource::collection($processors->items()),
            200,
            [
                'pagination' => [
                    'total' => $processors->total(),
                    'perPage' => $processors->perPage(),
                    'currentPage' => $processors->currentPage(),
                    'lastPage' => $processors->lastPage(),
                ],
            ]
        );
    }

    public function show(CardProcessor $cardProcessor)
    {
        return $this->successResponse('Procesadora obtenida correctamente.', new CardProcessorResource($cardProcessor), 200);
    }

    public function store(StoreCardProcessorRequest $request)
    {
        return $this->successResponse(
            'Procesadora registrada correctamente.',
            new CardProcessorResource($this->processorService->create($request->validated())),
            201
        );
    }

    public function update(UpdateCardProcessorRequest $request, CardProcessor $cardProcessor)
    {
        return $this->successResponse(
            'Procesadora actualizada correctamente.',
            new CardProcessorResource($this->processorService->update($cardProcessor, $request->validated())),
            200
        );
    }

    public function destroy(CardProcessor $cardProcessor)
    {
        $this->processorService->delete($cardProcessor);

        return $this->successResponse('Procesadora eliminada correctamente.', null, 200);
    }
}
