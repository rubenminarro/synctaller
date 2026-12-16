<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Caja o puesto de cobro (COB-01, reglas 6.41). Operarla exige el permiso y figurar entre sus usuarios autorizados,
 * también para el administrador. Los cambios de autorizados se auditan en la caja (`CashRegisterService`). Las
 * sesiones (COB-02) son de la caja: a lo sumo una sin cerrar.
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

    public function sessions(): HasMany
    {
        return $this->hasMany(CashSession::class);
    }

    /**
     * La sesión sin cerrar (abierta o con el cierre pendiente de aprobación), si la hay: a lo sumo una (COB-02).
     */
    public function currentSession(): HasOne
    {
        return $this->hasOne(CashSession::class, 'open_register_id');
    }

    /**
     * ¿Puede el usuario operar esta caja? Solo la lista de autorizados; el permiso lo comprueba cada ruta.
     */
    public function authorizes(User $user): bool
    {
        return $this->users()->whereKey($user->id)->exists();
    }
}
