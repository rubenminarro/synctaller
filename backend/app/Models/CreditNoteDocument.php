<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Adjunto de una nota de crédito (FAC-03, D-05): el PDF, el XML o la foto del documento emitido. Se audita (metadatos,
 * sin la ruta interna) y cada descarga deja un registro `downloaded`. La baja es lógica: el archivo se conserva (N-3).
 */
class CreditNoteDocument extends Model
{
    use Auditable, SoftDeletes;

    protected $fillable = [
        'invoice_credit_note_id',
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

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(InvoiceCreditNote::class, 'invoice_credit_note_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by')->withTrashed();
    }
}
