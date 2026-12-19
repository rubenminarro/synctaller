<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Procesadora de tarjeta (CON-02b, reglas 6.49, regla 8 del diseño de CON-02): la que liquida los cobros con tarjeta
 * y emite la factura-liquidación de su comisión. Inactiva, no se elige en liquidaciones nuevas; usada, no se elimina.
 */
class CardProcessor extends Model
{
    use Auditable;

    protected $fillable = [
        'name',
        'tax_id',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(CardSettlement::class);
    }
}
