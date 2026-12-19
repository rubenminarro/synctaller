<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Adjunto de una liquidación de tarjeta (CON-02b, P-5 y Q-2): la factura-liquidación de la procesadora, en PDF, XML o
 * foto. Como los adjuntos de las notas de crédito (FAC-03): se audita (sin la ruta interna), cada descarga deja un
 * registro `downloaded` y la baja es lógica (el archivo se conserva, N-3).
 */
class CardSettlementDocument extends Model
{
    use Auditable, SoftDeletes;

    protected $fillable = [
        'card_settlement_id',
        'original_name',
        'path',
        'mime',
        'size',
        'sha256',
        'notes',
        'uploaded_by',
        'deleted_by',
        'deletion_reason',
    ];

    /** La ruta interna del archivo no sale ni en la auditoría. */
    protected array $auditExclude = ['path'];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
        ];
    }

    public function cardSettlement(): BelongsTo
    {
        return $this->belongsTo(CardSettlement::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by')->withTrashed();
    }
}
