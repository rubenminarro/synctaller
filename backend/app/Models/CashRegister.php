<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Caja o puesto de cobro (COB-01, reglas 6.41). Operarla exige el permiso y figurar entre sus usuarios autorizados,
 * también para el administrador. Los cambios de autorizados se auditan en la caja (`CashRegisterService`).
 */
class CashRegister extends Model
{
    use Auditable;

    protected $fillable = [
        'name',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    /**
     * ¿Puede el usuario operar esta caja? Solo la lista de autorizados; el permiso lo comprueba cada ruta.
     */
    public function authorizes(User $user): bool
    {
        return $this->users()->whereKey($user->id)->exists();
    }
}
