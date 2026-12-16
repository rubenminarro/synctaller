<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * Establecimiento con dirección propia (FAC-08, reglas 6.10). Se enlaza con el timbrado por el código; la casa matriz
 * no se registra y usa el domicilio principal del taller. El código no cambia después del alta y no hay baja.
 */
class Establishment extends Model
{
    use Auditable;

    protected $fillable = [
        'code',
        'name',
        'address',
        'city',
    ];

    /**
     * Lo que la factura copia al emitirse desde este establecimiento.
     *
     * @return array{address: string, city: string|null}
     */
    public function forIssuerSnapshot(): array
    {
        return ['address' => $this->address, 'city' => filled($this->city) ? $this->city : null];
    }
}
