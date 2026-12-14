<?php

namespace App\Models;

use App\Enums\ApprovalMode;
use App\Enums\SensitiveOperation;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Política de una operación sensible del taller (SEG-04). Sin fila, la operación vale `none`.
 */
class OperationPolicy extends Model
{
    use Auditable;

    protected $fillable = [
        'operation',
        'mode',
        'min_amount',
        'min_age_days',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'operation' => SensitiveOperation::class,
            'mode' => ApprovalMode::class,
            'min_amount' => 'decimal:2',
            'min_age_days' => 'integer',
        ];
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by')->withTrashed();
    }

    public function auditContext(): array
    {
        return ['operation' => $this->operation?->value];
    }
}
