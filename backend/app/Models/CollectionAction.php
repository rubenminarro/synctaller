<?php

namespace App\Models;

use App\Enums\CollectionChannel;
use App\Enums\CollectionResult;
use App\Enums\FollowUpStatus;
use App\Enums\PaymentStatus;
use App\Enums\PromiseStatus;
use App\Enums\WithholdingStatus;
use App\Support\Decimal;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Gestión de cobranza (COB-06, docs/diseno-cob-cobranza.md, reglas 7 a 18): un contacto con el cliente por una deuda, con
 * la promesa de pago y el próximo contacto. No es un documento financiero: no cambia saldos, facturas ni pagos. Solo se
 * editan las notas, la persona contactada y el seguimiento (`CollectionService::update`); no se elimina.
 */
class CollectionAction extends Model
{
    use Auditable;

    protected $fillable = [
        'client_id',
        'invoice_id',
        'contacted_at',
        'channel',
        'result',
        'contact_name',
        'notes',
        'promised_amount',
        'promised_date',
        'next_contact_date',
        'assigned_to',
        'follow_up_status',
        'follow_up_done_at',
        'follow_up_done_by',
        'reminded_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'contacted_at' => 'datetime',
            'channel' => CollectionChannel::class,
            'result' => CollectionResult::class,
            'promised_amount' => 'decimal:2',
            'promised_date' => 'date',
            'next_contact_date' => 'date',
            'follow_up_status' => FollowUpStatus::class,
            'follow_up_done_at' => 'datetime',
            'reminded_at' => 'datetime',
        ];
    }

    /**
     * Pagos y retenciones vigentes del cliente (o de la factura de la gestión, si tiene una) con fecha entre el día del
     * contacto y la fecha prometida (regla 11). Expresión SQL sobre la fila de `collection_actions`, sin parámetros.
     */
    public static function promisePaidSql(): string
    {
        $registered = PaymentStatus::REGISTERED->value;
        $withholding = WithholdingStatus::REGISTERED->value;
        $window = fn (string $alias, string $date) => "{$alias}.invoice_id = i.id"
            .' and i.client_id = collection_actions.client_id'
            ." and (collection_actions.invoice_id is null or {$alias}.invoice_id = collection_actions.invoice_id)"
            ." and {$alias}.{$date} >= date(collection_actions.contacted_at)"
            ." and {$alias}.{$date} <= collection_actions.promised_date";

        return '((select coalesce(sum(p.amount), 0) from payments p, invoices i where '.$window('p', 'payment_date')
            ." and p.status = '{$registered}')"
            .' + (select coalesce(sum(w.amount), 0) from invoice_withholdings w, invoices i where '.$window('w', 'withholding_date')
            ." and w.status = '{$withholding}'))";
    }

    /**
     * Agrega `promise_paid` (lo pagado dentro del plazo de la promesa) a cada fila.
     */
    public function scopeWithPromisePaid(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('collection_actions.*');
        }

        return $query->selectRaw(self::promisePaidSql().' as promise_paid');
    }

    /**
     * Filtro por el estado derivado de la promesa (regla 11), con la misma expresión que `promise_paid`.
     */
    public function scopePromiseStatus(Builder $query, PromiseStatus $status): Builder
    {
        $paid = self::promisePaidSql();
        $today = today()->toDateString();
        $query->where('result', CollectionResult::PROMISE);

        return match ($status) {
            PromiseStatus::KEPT => $query->whereRaw("{$paid} >= collection_actions.promised_amount"),
            PromiseStatus::PENDING => $query->whereRaw("{$paid} < collection_actions.promised_amount")
                ->whereDate('promised_date', '>=', $today),
            PromiseStatus::BROKEN => $query->whereRaw("{$paid} < collection_actions.promised_amount")
                ->whereDate('promised_date', '<', $today),
        };
    }

    /**
     * Estado de la promesa (regla 11): cumplida si lo pagado en el plazo alcanza el importe, aunque sea antes de la
     * fecha; si no, pendiente hasta la fecha prometida e incumplida después. `null` si la gestión no es una promesa.
     */
    public function promiseStatus(): ?PromiseStatus
    {
        if ($this->result !== CollectionResult::PROMISE) {
            return null;
        }

        $paid = $this->promisePaid();

        if (bccomp($paid, (string) $this->promised_amount, 2) >= 0) {
            return PromiseStatus::KEPT;
        }

        return $this->promised_date->gte(today()) ? PromiseStatus::PENDING : PromiseStatus::BROKEN;
    }

    /**
     * Lo pagado dentro del plazo de la promesa: de `withPromisePaid` si se cargó; si no, con una consulta.
     */
    public function promisePaid(): string
    {
        $value = $this->getAttribute('promise_paid')
            ?? DB::table('collection_actions')->where('id', $this->id)->selectRaw(self::promisePaidSql().' as paid')->value('paid');

        return Decimal::of($value, 2);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function followUpCloser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'follow_up_done_by')->withTrashed();
    }

    public function auditContext(): array
    {
        return ['client_id' => $this->client_id];
    }
}
