<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexBankAccountRequest;
use App\Http\Requests\StoreBankAccountRequest;
use App\Http\Requests\UpdateBankAccountRequest;
use App\Http\Resources\BankAccountResource;
use App\Models\BankAccount;
use App\Services\BankAccountService;
use App\Traits\ApiResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Cuentas bancarias del taller (CON-01, reglas 6.48). Configurarlas es solo del administrador; el cajero las consulta
 * (matriz de permisos, "Fase 3").
 */
class BankAccountController extends Controller implements HasMiddleware
{
    use ApiResponse;

    public function __construct(
        protected BankAccountService $bankAccountService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:bank-accounts.index', only: ['index']),
            new Middleware('permission:bank-accounts.show', only: ['show']),
            new Middleware('permission:bank-accounts.store', only: ['store']),
            new Middleware('permission:bank-accounts.update', only: ['update']),
            new Middleware('permission:bank-accounts.destroy', only: ['destroy']),
        ];
    }

    public function index(IndexBankAccountRequest $request)
    {
        $search = trim((string) $request->input('search', ''));

        $accounts = BankAccount::query()
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('bank_name', 'like', "%{$search}%")
                ->orWhere('account_number', 'like', "%{$search}%")))
            ->when($request->filled('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->paginate($request->per_page ?? 10);

        return $this->successResponse(
            'Cuentas bancarias obtenidas correctamente.',
            BankAccountResource::collection($accounts->items()),
            200,
            [
                'pagination' => [
                    'total' => $accounts->total(),
                    'perPage' => $accounts->perPage(),
                    'currentPage' => $accounts->currentPage(),
                    'lastPage' => $accounts->lastPage(),
                ],
            ]
        );
    }

    public function show(BankAccount $bankAccount)
    {
        return $this->successResponse('Cuenta bancaria obtenida correctamente.', new BankAccountResource($bankAccount), 200);
    }

    public function store(StoreBankAccountRequest $request)
    {
        return $this->successResponse(
            'Cuenta bancaria registrada correctamente.',
            new BankAccountResource($this->bankAccountService->create($request->validated())),
            201
        );
    }

    public function update(UpdateBankAccountRequest $request, BankAccount $bankAccount)
    {
        return $this->successResponse(
            'Cuenta bancaria actualizada correctamente.',
            new BankAccountResource($this->bankAccountService->update($bankAccount, $request->validated())),
            200
        );
    }

    public function destroy(BankAccount $bankAccount)
    {
        $this->bankAccountService->delete($bankAccount);

        return $this->successResponse('Cuenta bancaria eliminada correctamente.', null, 200);
    }
}
