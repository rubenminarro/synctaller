<?php

namespace App\Models;

use App\Enums\BankAccountType;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * Cuenta bancaria del taller (CON-01, reglas 6.48). Es un catálogo: no tiene saldo ni movimientos. La acreditación
 * (CON-02), los lotes (CON-03) y la conciliación (CON-04) la usarán; una cuenta inactiva no se elige en operaciones
 * nuevas.
 */
class BankAccount extends Model
{
    use Auditable;

    protected $fillable = [
        'name',
        'bank_name',
        'account_type',
        'account_number',
        'holder_name',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'account_type' => BankAccountType::class,
            'is_active' => 'boolean',
        ];
    }
}
