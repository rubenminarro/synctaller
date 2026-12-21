<?php

namespace App\Services;

use App\Enums\BankReconciliationStatus;
use App\Enums\CancellationReasonCode;
use App\Enums\CardSettlementStatus;
use App\Enums\PaymentSettlementStatus;
use App\Enums\ReconciliationMovementType;
use App\Exceptions\BankReconciliationException;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\BankReconciliationUnregisteredLine;
use App\Models\CardSettlement;
use App\Models\PaymentBatchSettlement;
use App\Models\PaymentSettlement;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Conciliación manual de una cuenta del taller contra el extracto (CON-04, reglas de negocio 6.51,
 * docs/diseno-con-04.md). Compara entradas, sin saldos (regla 3): los movimientos del sistema son las acreditaciones
 * sueltas confirmadas, las liquidaciones de tarjeta registradas y las acreditaciones de lote confirmadas, cada una por su
 * `credited_amount` y su `credited_on` (regla 2). Nunca cambia cobros, acreditaciones ni saldos.
 *
 * Orden de bloqueo: cuenta → conciliación → movimiento. La anulación de un movimiento bloquea el movimiento y consulta
 * sus marcas sin bloquear la conciliación (`ensureNotReconciled`), así que los dos caminos no se cruzan; la columna única
 * `open_movement_key` cubre la carrera entre dos conciliaciones.
 */
class BankReconciliationService
{
    public function create(array $data, User $user): BankReconciliation
    {
        return DB::transaction(function () use ($data, $user) {
            $account = BankAccount::whereKey($data['bank_account_id'])->lockForUpdate()->firstOrFail();
            $start = Carbon::parse($data['period_start'])->startOfDay();
            $end = Carbon::parse($data['period_end'])->startOfDay();

            if (BankReconciliation::where('bank_account_id', $account->id)->where('status', BankReconciliationStatus::OPEN)->exists()) {
                throw $this->openExists($account);
            }

            $this->ensureNoOverlap($account, $start, $end);

            try {
                $reconciliation = BankReconciliation::create([
                    'bank_account_id' => $account->id,
                    'period_start' => $start->toDateString(),
                    'period_end' => $end->toDateString(),
                    'statement_reference' => $data['statement_reference'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'status' => BankReconciliationStatus::OPEN,
                    'open_bank_account_id' => $account->id,
                    'created_by' => $user->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->openExists($account);
            }

            return $this->load($reconciliation);
        });
    }

    /**
     * Período, referencia y notas, mientras está abierta. El período no puede dejar afuera un movimiento ya marcado:
     * el fin no puede quedar antes de la fecha de acreditación de ninguno (los anteriores al inicio son arrastre).
     */
    public function update(BankReconciliation $reconciliation, array $data): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $data) {
            $account = BankAccount::whereKey($reconciliation->bank_account_id)->lockForUpdate()->firstOrFail();
            $reconciliation = $this->lockOpen($reconciliation);

            $start = Carbon::parse($data['period_start'] ?? $reconciliation->period_start)->startOfDay();
            $end = Carbon::parse($data['period_end'] ?? $reconciliation->period_end)->startOfDay();

            if ($end->lt($start)) {
                throw ValidationException::withMessages([
                    'period_end' => 'La fecha hasta no puede ser anterior a la fecha desde.',
                ]);
            }

            $lastMarked = $reconciliation->items()->max('credited_on');

            if ($lastMarked !== null && $end->lt(Carbon::parse($lastMarked)->startOfDay())) {
                throw ValidationException::withMessages([
                    'period_end' => 'El período no puede dejar afuera un movimiento ya marcado: primero desmárquelo.',
                ]);
            }

            $this->ensureNoOverlap($account, $start, $end, $reconciliation->id);

            $reconciliation->fill([
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
            ]);

            foreach (['statement_reference', 'notes'] as $field) {
                if (array_key_exists($field, $data)) {
                    $reconciliation->{$field} = $data[$field];
                }
            }

            $reconciliation->save();

            return $this->load($reconciliation);
        });
    }

    /**
     * Marca uno o varios movimientos (reglas 4 a 6). Todos o ninguno.
     *
     * @param  list<array{type: string, id: int, statement_date?: string|null}>  $movements
     */
    public function mark(BankReconciliation $reconciliation, array $movements, User $user): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $movements, $user) {
            $reconciliation = $this->lockOpen($reconciliation);

            foreach ($movements as $movement) {
                $type = ReconciliationMovementType::from($movement['type']);
                $model = $this->lockMovement($type, (int) $movement['id']);

                if ($model === null || ! $this->isReconcilable($type, $model, $reconciliation)) {
                    throw new BankReconciliationException(
                        'El movimiento no se puede conciliar aquí: tiene que ser de la cuenta de la conciliación, estar acreditado y tener fecha hasta el fin del período.',
                        422,
                        'MOVEMENT_NOT_RECONCILABLE'
                    );
                }

                $key = $type->key($model->id);

                // Lectura sin bloqueo: el movimiento bloqueado ya ordena a quienes lo marcan. Si igual se cruzan dos
                // conciliaciones, lo frena la columna única.
                if (BankReconciliationItem::where('open_movement_key', $key)->exists()) {
                    throw $this->alreadyReconciled();
                }

                $statementDate = $movement['statement_date'] ?? null;

                if ($statementDate !== null && $model->credited_on->toDateString() === Carbon::parse($statementDate)->toDateString()) {
                    $statementDate = null;
                }

                try {
                    BankReconciliationItem::create([
                        'bank_reconciliation_id' => $reconciliation->id,
                        $type->itemColumn() => $model->id,
                        'open_movement_key' => $key,
                        'amount' => $model->credited_amount,
                        'credited_on' => $model->credited_on->toDateString(),
                        'statement_date' => $statementDate,
                        'created_by' => $user->id,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw $this->alreadyReconciled();
                }
            }

            return $this->load($reconciliation);
        });
    }

    public function unmark(BankReconciliation $reconciliation, BankReconciliationItem $item): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $item) {
            $reconciliation = $this->lockOpen($reconciliation);
            BankReconciliationItem::whereKey($item->id)->lockForUpdate()->firstOrFail()->delete();

            return $this->load($reconciliation);
        });
    }

    public function addUnregisteredLine(BankReconciliation $reconciliation, array $data, User $user): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $data, $user) {
            $reconciliation = $this->lockOpen($reconciliation);

            $reconciliation->unregisteredLines()->create([
                'statement_date' => $data['statement_date'],
                'amount' => Decimal::of($data['amount'], 2),
                'description' => $data['description'],
                'created_by' => $user->id,
            ]);

            return $this->load($reconciliation);
        });
    }

    public function deleteUnregisteredLine(BankReconciliation $reconciliation, BankReconciliationUnregisteredLine $line): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $line) {
            $reconciliation = $this->lockOpen($reconciliation);
            BankReconciliationUnregisteredLine::whereKey($line->id)->lockForUpdate()->firstOrFail()->delete();

            return $this->load($reconciliation);
        });
    }

    /**
     * Cierra la conciliación (regla 9): guarda los totales, quién y cuándo. Puede quedar con movimientos sin conciliar:
     * aparecen en la siguiente conciliación de la cuenta.
     */
    public function close(BankReconciliation $reconciliation, User $user): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $user) {
            $reconciliation = $this->lockOpen($reconciliation);
            $totals = $this->totals($reconciliation);

            $reconciliation->update([
                'status' => BankReconciliationStatus::CLOSED,
                'open_bank_account_id' => null,
                'reconciled_amount' => $totals['reconciled_amount'],
                'reconciled_count' => $totals['reconciled_count'],
                'unreconciled_amount' => $totals['unreconciled_amount'],
                'unreconciled_count' => $totals['unreconciled_count'],
                'unregistered_amount' => $totals['unregistered_amount'],
                'closed_at' => now(),
                'closed_by' => $user->id,
            ]);

            return $this->load($reconciliation);
        });
    }

    /**
     * Anula la conciliación, abierta o cerrada (regla 12): libera todos sus movimientos. Solo administrador, sin
     * política de aprobación (P-7).
     */
    public function cancel(BankReconciliation $reconciliation, string $reason, User $user, ?CancellationReasonCode $reasonCode = null): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $reason, $user, $reasonCode) {
            $reconciliation = BankReconciliation::whereKey($reconciliation->id)->lockForUpdate()->firstOrFail();

            if ($reconciliation->status === BankReconciliationStatus::CANCELLED) {
                throw new BankReconciliationException('La conciliación ya está anulada.', 409, 'BANK_RECONCILIATION_NOT_CANCELLABLE');
            }

            // Anulada abierta, guarda los totales que tenía: si no, el historial la mostraría en cero.
            $frozen = $reconciliation->status === BankReconciliationStatus::OPEN
                ? Arr::except($this->totals($reconciliation), 'statement_credits_total')
                : [];

            $reconciliation->update([
                ...$frozen,
                'status' => BankReconciliationStatus::CANCELLED,
                'open_bank_account_id' => null,
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancellation_reason' => $reason,
                'cancellation_reason_code' => $reasonCode,
            ]);

            // Una por una, no en masa: así cada marca liberada deja su traza en la auditoría.
            $reconciliation->items()->whereNotNull('open_movement_key')->orderBy('id')->get()
                ->each(fn (BankReconciliationItem $item) => $item->update(['open_movement_key' => null]));

            return $this->load($reconciliation);
        });
    }

    /**
     * Totales de la regla 8: calculados si está abierta; si no, los guardados al cerrar o al anularla abierta.
     *
     * @return array{reconciled_amount: string, reconciled_count: int, unreconciled_amount: string, unreconciled_count: int, unregistered_amount: string, statement_credits_total: string}
     */
    public function totals(BankReconciliation $reconciliation): array
    {
        if ($reconciliation->status === BankReconciliationStatus::OPEN) {
            $items = $reconciliation->items()->selectRaw('count(*) as quantity, coalesce(sum(amount), 0) as total')->first();
            $pending = DB::query()
                ->fromSub($this->movementsQuery($reconciliation->bank_account_id, $reconciliation->period_end, null), 'movements')
                ->selectRaw('count(*) as quantity, coalesce(sum(amount), 0) as total')
                ->first();

            $reconciled = Decimal::of($items->total, 2);
            $reconciledCount = (int) $items->quantity;
            $unreconciled = Decimal::of($pending->total, 2);
            $unreconciledCount = (int) $pending->quantity;
            $unregistered = Decimal::of($reconciliation->unregisteredLines()->sum('amount'), 2);
        } else {
            $reconciled = Decimal::of($reconciliation->reconciled_amount, 2);
            $reconciledCount = (int) $reconciliation->reconciled_count;
            $unreconciled = Decimal::of($reconciliation->unreconciled_amount, 2);
            $unreconciledCount = (int) $reconciliation->unreconciled_count;
            $unregistered = Decimal::of($reconciliation->unregistered_amount, 2);
        }

        return [
            'reconciled_amount' => $reconciled,
            'reconciled_count' => $reconciledCount,
            'unreconciled_amount' => $unreconciled,
            'unreconciled_count' => $unreconciledCount,
            'unregistered_amount' => $unregistered,
            'statement_credits_total' => bcadd($reconciled, $unregistered, 2),
        ];
    }

    /**
     * Movimientos del sistema de la cuenta con acreditación hasta `$until` y sin marca vigente, más los marcados en
     * `$includeMarkedIn` (una conciliación), si se indica. Columnas: `type`, `id`, `credited_on`, `amount`.
     */
    public function movementsQuery(int $accountId, Carbon|string $until, ?int $includeMarkedIn): Builder
    {
        $until = Carbon::parse($until)->toDateString();

        $branch = function (string $table, ReconciliationMovementType $type, mixed $status) use ($accountId, $until, $includeMarkedIn): Builder {
            $column = $type->itemColumn();

            return DB::table($table)
                ->selectRaw('? as type, id, credited_on, credited_amount as amount', [$type->value])
                ->where('bank_account_id', $accountId)
                ->where('status', $status)
                ->whereDate('credited_on', '<=', $until)
                ->whereNotExists(fn (Builder $marks) => $marks
                    ->from('bank_reconciliation_items')
                    ->whereColumn("bank_reconciliation_items.{$column}", "{$table}.id")
                    ->whereNotNull('bank_reconciliation_items.open_movement_key')
                    ->when($includeMarkedIn !== null, fn (Builder $q) => $q->where('bank_reconciliation_items.bank_reconciliation_id', '!=', $includeMarkedIn)));
        };

        return $branch('payment_settlements', ReconciliationMovementType::PAYMENT_SETTLEMENT, PaymentSettlementStatus::CONFIRMED->value)
            ->whereNull('card_settlement_id')
            ->whereNull('payment_batch_settlement_id')
            ->unionAll($branch('card_settlements', ReconciliationMovementType::CARD_SETTLEMENT, CardSettlementStatus::REGISTERED->value))
            ->unionAll($branch('payment_batch_settlements', ReconciliationMovementType::PAYMENT_BATCH_SETTLEMENT, PaymentSettlementStatus::CONFIRMED->value));
    }

    /**
     * Candidatos de la conciliación (regla 4), paginados: los marcados en ella y los sin conciliar hasta el fin del
     * período, del más antiguo al más nuevo. Cada fila trae los datos de `describe()`, su clave, si es de un período
     * anterior (arrastre) y su marca en esta conciliación, o `null`.
     */
    public function candidates(BankReconciliation $reconciliation, int $perPage): LengthAwarePaginator
    {
        $page = DB::query()
            ->fromSub($this->movementsQuery($reconciliation->bank_account_id, $reconciliation->period_end, $reconciliation->id), 'movements')
            ->orderBy('credited_on')
            ->orderBy('type')
            ->orderBy('id')
            ->paginate($perPage);

        $rows = collect($page->items());
        $described = $this->describe($rows->map(fn (object $row) => ['type' => $row->type, 'id' => (int) $row->id]));
        $items = $reconciliation->items()->get()
            ->keyBy(fn (BankReconciliationItem $item) => $item->movementType()->key($item->movementId()));

        return $page->through(function (object $row) use ($described, $items, $reconciliation) {
            $key = "{$row->type}:{$row->id}";
            $item = $items->get($key);
            $creditedOn = Carbon::parse($row->credited_on)->startOfDay();

            return [
                ...($described[$key] ?? ['type' => $row->type, 'id' => (int) $row->id]),
                'key' => $key,
                'credited_on' => $creditedOn->toDateString(),
                'amount' => Decimal::of($row->amount, 2),
                'is_carried_over' => $creditedOn->lt($reconciliation->period_start),
                'item' => $item === null ? null : [
                    'id' => $item->id,
                    'statement_date' => $item->statement_date?->toDateString(),
                ],
            ];
        });
    }

    /**
     * Datos para mostrar de cada movimiento: tipo (transferencia, cheque, liquidación o lote), código, referencia y
     * pagador o procesadora. Indexado por la clave del movimiento (`payment_settlement:12`).
     *
     * @param  iterable<array{type: string, id: int}>  $movements
     * @return array<string, array{type: string, type_label: string, id: int, code: string|null, reference: string|null, payer: string|null, payment_batch_id: int|null}>
     */
    public function describe(iterable $movements): array
    {
        $ids = [];

        foreach ($movements as $movement) {
            $ids[$movement['type']][] = (int) $movement['id'];
        }

        $described = [];

        foreach (PaymentSettlement::whereKey($ids[ReconciliationMovementType::PAYMENT_SETTLEMENT->value] ?? [])->with('payment.invoice')->get() as $settlement) {
            $payment = $settlement->payment;
            $described[ReconciliationMovementType::PAYMENT_SETTLEMENT->key($settlement->id)] = [
                'type' => ReconciliationMovementType::PAYMENT_SETTLEMENT->value,
                'type_label' => $payment->method->label(),
                'id' => $settlement->id,
                'code' => $payment->receipt_number,
                'reference' => $payment->reference,
                'payer' => $payment->invoice?->customer_name,
                'payment_batch_id' => null,
            ];
        }

        foreach (CardSettlement::whereKey($ids[ReconciliationMovementType::CARD_SETTLEMENT->value] ?? [])->with('processor')->get() as $settlement) {
            $described[ReconciliationMovementType::CARD_SETTLEMENT->key($settlement->id)] = [
                'type' => ReconciliationMovementType::CARD_SETTLEMENT->value,
                'type_label' => 'Liquidación de tarjeta',
                'id' => $settlement->id,
                'code' => $settlement->document_number,
                'reference' => null,
                'payer' => $settlement->processor?->name,
                'payment_batch_id' => null,
            ];
        }

        foreach (PaymentBatchSettlement::whereKey($ids[ReconciliationMovementType::PAYMENT_BATCH_SETTLEMENT->value] ?? [])->with('batch.client')->get() as $settlement) {
            $described[ReconciliationMovementType::PAYMENT_BATCH_SETTLEMENT->key($settlement->id)] = [
                'type' => ReconciliationMovementType::PAYMENT_BATCH_SETTLEMENT->value,
                'type_label' => 'Lote de pago',
                'id' => $settlement->id,
                'code' => $settlement->batch?->code,
                'reference' => $settlement->batch?->reference,
                'payer' => $settlement->batch?->client?->display_name,
                'payment_batch_id' => $settlement->payment_batch_id,
            ];
        }

        return $described;
    }

    /**
     * Regla 13: un movimiento marcado en una conciliación vigente no se anula. La llaman las anulaciones de las
     * acreditaciones, las liquidaciones y las acreditaciones de lote con el movimiento ya bloqueado: consulta las marcas
     * sin bloquear la conciliación.
     *
     * Lectura con bloqueo compartido: en MySQL (REPEATABLE READ) una lectura común usa la foto de la transacción, tomada
     * antes de esperar el bloqueo del movimiento, y no ve una marca que se guardó mientras tanto (encontrado con el
     * escenario `conciliacion` de `billing_concurrency.php`).
     */
    public function ensureNotReconciled(ReconciliationMovementType $type, int $id): void
    {
        $item = BankReconciliationItem::where('open_movement_key', $type->key($id))->sharedLock()->first()?->load('reconciliation.bankAccount');

        if ($item === null) {
            return;
        }

        // La conciliación se lee sin bloqueo (bloquearla cruzaría el orden cuenta → conciliación → movimiento): si es
        // más nueva que la foto de la transacción no se ve, y el mensaje queda sin sus datos.
        $reconciliation = $item->reconciliation;
        $where = $reconciliation === null ? '' : sprintf(
            ' (%s, del %s al %s)',
            $reconciliation->bankAccount?->name,
            $reconciliation->period_start->format('d/m/Y'),
            $reconciliation->period_end->format('d/m/Y')
        );
        $next = $reconciliation?->status === BankReconciliationStatus::CLOSED
            ? 'primero el administrador anula la conciliación'
            : 'primero desmárquelo en la conciliación o anule la conciliación';

        throw new BankReconciliationException(
            "El movimiento está conciliado{$where}: {$next}.",
            409,
            'SETTLEMENT_RECONCILED'
        );
    }

    public function load(BankReconciliation $reconciliation): BankReconciliation
    {
        return $reconciliation->load([
            'bankAccount',
            'items' => fn ($q) => $q->orderBy('credited_on')->orderBy('id'),
            'unregisteredLines' => fn ($q) => $q->orderBy('statement_date')->orderBy('id'),
            'unregisteredLines.creator',
            'documents.uploader',
            'creator',
            'closer',
            'canceller',
        ]);
    }

    private function lockOpen(BankReconciliation $reconciliation): BankReconciliation
    {
        $reconciliation = BankReconciliation::whereKey($reconciliation->id)->lockForUpdate()->firstOrFail();

        if ($reconciliation->status !== BankReconciliationStatus::OPEN) {
            throw new BankReconciliationException(
                $reconciliation->status === BankReconciliationStatus::CLOSED
                    ? 'La conciliación está cerrada: no admite cambios. Para corregirla, el administrador la anula y se hace de nuevo.'
                    : 'La conciliación está anulada: no admite cambios.',
                409,
                'BANK_RECONCILIATION_NOT_OPEN'
            );
        }

        return $reconciliation;
    }

    private function lockMovement(ReconciliationMovementType $type, int $id): PaymentSettlement|CardSettlement|PaymentBatchSettlement|null
    {
        $class = match ($type) {
            ReconciliationMovementType::PAYMENT_SETTLEMENT => PaymentSettlement::class,
            ReconciliationMovementType::CARD_SETTLEMENT => CardSettlement::class,
            ReconciliationMovementType::PAYMENT_BATCH_SETTLEMENT => PaymentBatchSettlement::class,
        };

        return $class::whereKey($id)->lockForUpdate()->first();
    }

    /**
     * Regla 4: de la cuenta, vigente según la regla 2 y con acreditación hasta el fin del período.
     */
    private function isReconcilable(ReconciliationMovementType $type, Model $movement, BankReconciliation $reconciliation): bool
    {
        $current = match ($type) {
            ReconciliationMovementType::PAYMENT_SETTLEMENT => $movement->status === PaymentSettlementStatus::CONFIRMED
                && $movement->card_settlement_id === null
                && $movement->payment_batch_settlement_id === null,
            ReconciliationMovementType::CARD_SETTLEMENT => $movement->status === CardSettlementStatus::REGISTERED,
            ReconciliationMovementType::PAYMENT_BATCH_SETTLEMENT => $movement->status === PaymentSettlementStatus::CONFIRMED,
        };

        return $current
            && $movement->bank_account_id === $reconciliation->bank_account_id
            && $movement->credited_on !== null
            && $movement->credited_on->lte($reconciliation->period_end);
    }

    /**
     * Regla 10: los períodos de las conciliaciones vigentes de la cuenta no se superponen. Se llama con la cuenta
     * bloqueada.
     */
    private function ensureNoOverlap(BankAccount $account, Carbon $start, Carbon $end, ?int $exceptId = null): void
    {
        $overlap = BankReconciliation::where('bank_account_id', $account->id)
            ->current()
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->whereDate('period_start', '<=', $end->toDateString())
            ->whereDate('period_end', '>=', $start->toDateString())
            ->orderBy('period_start')
            ->first();

        if ($overlap !== null) {
            throw new BankReconciliationException(
                "El período se superpone con otra conciliación de la cuenta {$account->name} (del {$overlap->period_start->format('d/m/Y')} al {$overlap->period_end->format('d/m/Y')}).",
                409,
                'BANK_RECONCILIATION_PERIOD_OVERLAP'
            );
        }
    }

    private function openExists(BankAccount $account): BankReconciliationException
    {
        return new BankReconciliationException(
            "La cuenta {$account->name} ya tiene una conciliación abierta: ciérrela o anúlela antes de abrir otra.",
            409,
            'BANK_RECONCILIATION_OPEN_EXISTS'
        );
    }

    private function alreadyReconciled(): BankReconciliationException
    {
        return new BankReconciliationException(
            'El movimiento ya está conciliado en otra conciliación vigente.',
            409,
            'MOVEMENT_ALREADY_RECONCILED'
        );
    }
}
