<?php

namespace App\Services;

use App\Enums\AuditEvent;
use App\Models\CashRegister;
use Illuminate\Support\Facades\DB;

/**
 * Cajas o puestos y sus usuarios autorizados (COB-01, reglas 6.41). La lista de autorizados se reemplaza entera y el
 * cambio queda en la auditoría de la caja. Las reglas que dependen de las sesiones (no desactivar con una sesión
 * abierta, no dar de baja una caja con sesiones) llegan con COB-02.
 */
class CashRegisterService
{
    public function __construct(
        protected AuditLogger $auditLogger
    ) {}

    public function create(array $data): CashRegister
    {
        return DB::transaction(function () use ($data) {
            $register = CashRegister::create($this->attributes($data));
            $this->syncUsers($register, $data['user_ids'] ?? []);

            return $this->load($register);
        });
    }

    public function update(CashRegister $register, array $data): CashRegister
    {
        return DB::transaction(function () use ($register, $data) {
            $register = CashRegister::whereKey($register->id)->lockForUpdate()->firstOrFail();
            $register->update($this->attributes($data));

            if (array_key_exists('user_ids', $data)) {
                $this->syncUsers($register, $data['user_ids'] ?? []);
            }

            return $this->load($register);
        });
    }

    public function delete(CashRegister $register): void
    {
        DB::transaction(function () use ($register) {
            CashRegister::whereKey($register->id)->lockForUpdate()->firstOrFail()->delete();
        });
    }

    public function load(CashRegister $register): CashRegister
    {
        return $register->refresh()->load(['users' => fn ($query) => $query->orderBy('first_name')->orderBy('last_name')]);
    }

    private function attributes(array $data): array
    {
        return array_intersect_key($data, array_flip(['name', 'is_active']));
    }

    /**
     * Reemplaza los autorizados y, si cambiaron, lo registra en la auditoría de la caja (antes y después, por usuario).
     *
     * @param  int[]  $userIds
     */
    private function syncUsers(CashRegister $register, array $userIds): void
    {
        $before = $register->users()->orderBy('users.id')->pluck('users.name', 'users.id')->all();
        $register->users()->sync(array_values(array_unique($userIds)));
        $after = $register->users()->orderBy('users.id')->pluck('users.name', 'users.id')->all();

        if ($before !== $after) {
            $this->auditLogger->record(
                AuditEvent::UPDATED,
                $register,
                ['users' => array_values($before)],
                ['users' => array_values($after)]
            );
        }
    }
}
