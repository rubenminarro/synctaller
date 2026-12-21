<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Extracto adjunto a una conciliación (CON-04, P-8), en PDF o imagen, sobre `SecureFileStorage`: se audita (sin la
 * ruta interna) y cada descarga deja un registro `downloaded`. Opcional, uno o varios.
 */
class BankReconciliationDocument extends Model
{
    use Auditable;

    protected $fillable = [
        'bank_reconciliation_id',
        'original_name',
        'path',
        'mime',
        'size',
        'sha256',
        'notes',
        'uploaded_by',
    ];

    /** La ruta interna del archivo no sale ni en la auditoría. */
    protected array $auditExclude = ['path'];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
        ];
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(BankReconciliation::class, 'bank_reconciliation_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by')->withTrashed();
    }
}
