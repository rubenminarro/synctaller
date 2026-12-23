<?php

namespace App\Http\Controllers\Api;

use App\Enums\FollowUpStatus;
use App\Enums\InvoiceRecipientType;
use App\Enums\PromiseStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\IndexCollectionActionRequest;
use App\Http\Requests\StoreCollectionActionRequest;
use App\Http\Requests\UpdateCollectionActionRequest;
use App\Http\Resources\CollectionActionResource;
use App\Models\CollectionAction;
use App\Models\Insurer;
use App\Models\User;
use App\Services\CollectionService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Gestiones de cobranza (COB-06, docs/diseno-cob-cobranza.md): listado con la agenda de seguimientos, alta y edición
 * limitada. Sin baja (la matriz no prevé `collection-actions.destroy`).
 */
class CollectionActionController extends Controller implements HasMiddleware
{
    use ApiResponse;

    /** ASE-02: la aseguradora vigente del cliente y el siniestro de la factura (reglas 10 y 12 de docs/diseno-ase.md). */
    private const RELATIONS = ['client.insurer', 'invoice.allocation.claim.reception.vehicle', 'assignee', 'creator', 'followUpCloser'];

    public function __construct(
        protected CollectionService $collectionService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:collection-actions.index', only: ['index', 'show']),
            new Middleware('permission:collection-actions.store', only: ['store', 'assignees']),
            new Middleware('permission:collection-actions.update', only: ['update']),
        ];
    }

    public function index(IndexCollectionActionRequest $request)
    {
        $agenda = $request->filled('follow_up_until');

        $actions = CollectionAction::query()
            ->withPromisePaid()
            ->with(self::RELATIONS)
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->client_id))
            // ASE-02 (regla 11): clientes de aseguradoras, también de las eliminadas, como reports/receivables.
            ->when($request->filled('recipient_type'), fn ($q) => InvoiceRecipientType::from($request->recipient_type) === InvoiceRecipientType::INSURER
                ? $q->whereIn('client_id', Insurer::withTrashed()->select('client_id'))
                : $q->whereNotIn('client_id', Insurer::withTrashed()->select('client_id')))
            ->when($request->filled('invoice_id'), fn ($q) => $q->where('invoice_id', $request->invoice_id))
            ->when($request->filled('result'), fn ($q) => $q->where('result', $request->result))
            ->when($request->filled('assigned_to'), fn ($q) => $q->where('assigned_to', $request->assigned_to))
            ->when($request->filled('follow_up_status'), fn ($q) => $q->where('follow_up_status', $request->follow_up_status))
            ->when($request->filled('promise_status'), fn ($q) => $q->promiseStatus(PromiseStatus::from($request->promise_status)))
            // La agenda: seguimientos pendientes con fecha hasta ese día, los más atrasados primero.
            ->when($agenda, fn ($q) => $q
                ->where('follow_up_status', FollowUpStatus::PENDING)
                ->whereDate('next_contact_date', '<=', $request->follow_up_until)
                ->orderBy('next_contact_date'))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('contacted_at', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('contacted_at', '<=', $request->date_to))
            ->orderByDesc('contacted_at')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return $this->successResponse(
            'Gestiones de cobranza obtenidas correctamente.',
            CollectionActionResource::collection($actions->items()),
            200,
            [
                'pagination' => [
                    'total' => $actions->total(),
                    'perPage' => $actions->perPage(),
                    'currentPage' => $actions->currentPage(),
                    'lastPage' => $actions->lastPage(),
                ],
            ]
        );
    }

    /**
     * Usuarios que pueden ser responsables de un seguimiento (regla 12): los activos con `collection-actions.store`.
     * Para el selector del formulario: el cajero no tiene acceso a la lista de usuarios.
     */
    public function assignees()
    {
        $users = User::permission('collection-actions.store')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->map(fn (User $user) => ['id' => $user->id, 'name' => trim("{$user->first_name} {$user->last_name}")])
            ->values();

        return $this->successResponse('Responsables obtenidos correctamente.', $users, 200);
    }

    public function show(CollectionAction $collectionAction)
    {
        return $this->successResponse(
            'Gestión de cobranza obtenida correctamente.',
            new CollectionActionResource($this->load($collectionAction)),
            200
        );
    }

    public function store(StoreCollectionActionRequest $request)
    {
        $action = $this->collectionService->create($request->validated(), $request->user());

        return $this->successResponse(
            'Gestión de cobranza registrada correctamente.',
            new CollectionActionResource($this->load($action)),
            201
        );
    }

    public function update(UpdateCollectionActionRequest $request, CollectionAction $collectionAction)
    {
        $action = $this->collectionService->update($collectionAction, $request->validated(), $request->user());

        return $this->successResponse(
            'Gestión de cobranza actualizada correctamente.',
            new CollectionActionResource($this->load($action)),
            200
        );
    }

    private function load(CollectionAction $action): CollectionAction
    {
        return CollectionAction::query()->withPromisePaid()->with(self::RELATIONS)->findOrFail($action->id);
    }
}
