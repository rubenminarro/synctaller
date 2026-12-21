<?php

namespace App\Services;

use App\Exceptions\BankAccountException;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\CardSettlement;
use App\Models\PaymentSettlement;
use Illuminate\Support\Facades\DB;

/**
 * Cuentas bancarias del taller (CON-01, reglas 6.48). Los textos se guardan sin espacios de más y el par banco y
 * número no se repite, comparado sin mayúsculas (regla 2). Desde CON-02a, una cuenta usada en una acreditación o, desde
 * CON-02b, en una liquidación de tarjeta o, desde CON-04, en una conciliación (también anuladas) se desactiva en lugar
 * de eliminarse (`BANK_ACCOUNT_IN_USE`).
 */
class BankAccountService
{
    private const FIELDS = ['name', 'bank_name', 'account_type', 'account_number', 'holder_name', 'is_active', 'notes'];

    /**
     * Campos de texto de una línea: se recortan y se colapsan los espacios internos.
     */
    private const SINGLE_LINE = ['name', 'bank_name', 'account_number', 'holder_name'];

    public function create(array $data): BankAccount
    {
        return DB::transaction(function () use ($data) {
            $attributes = $this->attributes($data);
            $this->ensureUnique($attributes['bank_name'], $attributes['account_number']);

            return BankAccount::create($attributes)->refresh();
        });
    }

    public function update(BankAccount $account, array $data): BankAccount
    {
        return DB::transaction(function () use ($account, $data) {
            $account = BankAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $attributes = $this->attributes($data);

            if (array_key_exists('bank_name', $attributes) || array_key_exists('account_number', $attributes)) {
                $this->ensureUnique(
                    $attributes['bank_name'] ?? $account->bank_name,
                    $attributes['account_number'] ?? $account->account_number,
                    $account->id
                );
            }

            $account->update($attributes);

            return $account->refresh();
        });
    }

    public function delete(BankAccount $account): void
    {
        DB::transaction(function () use ($account) {
            $account = BankAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();

            if (PaymentSettlement::where('bank_account_id', $account->id)->exists()
                || CardSettlement::where('bank_account_id', $account->id)->exists()
                || BankReconciliation::where('bank_account_id', $account->id)->exists()) {
                throw new BankAccountException(
                    "La cuenta {$account->name} tiene acreditaciones o conciliaciones registradas: no se puede eliminar. Desactívela para que no se elija en operaciones nuevas.",
                    409,
                    'BANK_ACCOUNT_IN_USE'
                );
            }

            $account->delete();
        });
    }

    /**
     * Regla 2: banco y número únicos, sin distinguir mayúsculas. Los valores guardados ya no tienen espacios de más.
     */
    private function ensureUnique(string $bankName, string $accountNumber, ?int $exceptId = null): void
    {
        $duplicated = BankAccount::query()
            ->whereRaw('LOWER(bank_name) = ?', [mb_strtolower($bankName)])
            ->whereRaw('LOWER(account_number) = ?', [mb_strtolower($accountNumber)])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->lockForUpdate()
            ->first();

        if ($duplicated !== null) {
            throw new BankAccountException(
                "Ya existe la cuenta {$duplicated->name} con el número {$accountNumber} en {$duplicated->bank_name}.",
                409,
                'BANK_ACCOUNT_DUPLICATED'
            );
        }
    }

    private function attributes(array $data): array
    {
        $attributes = array_intersect_key($data, array_flip(self::FIELDS));

        foreach (self::SINGLE_LINE as $field) {
            if (isset($attributes[$field]) && is_string($attributes[$field])) {
                $attributes[$field] = trim(preg_replace('/\s+/u', ' ', $attributes[$field]));
            }
        }

        return $attributes;
    }
}
