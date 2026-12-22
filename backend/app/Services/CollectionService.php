<?php

namespace App\Services;

use App\Enums\CollectionResult;
use App\Enums\FollowUpStatus;
use App\Enums\InvoiceStatus;
use App\Models\CollectionAction;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gestiones de cobranza (COB-06, docs/diseno-cob-cobranza.md, reglas 7 a 18): alta, edición limitada, seguimiento y
 * recordatorio en la bandeja interna. No toca saldos ni documentos: el estado de la promesa lo deriva el modelo.
 */
class CollectionService
{
    public function __construct(
        protected InternalNotificationService $internalNotifications
    ) {}

    /**
     * Registra la gestión. Cierra antes los seguimientos pendientes del mismo cliente: la gestión nueva prueba que se
     * hizo el contacto (regla 13, P-6). Con próximo contacto, el responsable es el indicado o quien registra (regla 12).
     *
     * @param  array<string, mixed>  $data  Validado por `StoreCollectionActionRequest`.
     */
    public function create(array $data, User $user): CollectionAction
    {
        return DB::transaction(function () use ($data, $user) {
            $this->closePendingFollowUps((int) $data['client_id'], $user);

            $promise = ($data['result'] ?? null) === CollectionResult::PROMISE->value;
            $followUp = ! empty($data['next_contact_date']);

            return CollectionAction::create([
                'client_id' => $data['client_id'],
                'invoice_id' => $data['invoice_id'] ?? null,
                'contacted_at' => $data['contacted_at'] ?? now(),
                'channel' => $data['channel'],
                'result' => $data['result'],
                'contact_name' => $data['contact_name'] ?? null,
                'notes' => $data['notes'] ?? null,
                'promised_amount' => $promise ? $data['promised_amount'] : null,
                'promised_date' => $promise ? $data['promised_date'] : null,
                'next_contact_date' => $followUp ? $data['next_contact_date'] : null,
                'assigned_to' => $followUp ? ($data['assigned_to'] ?? $user->id) : null,
                'follow_up_status' => $followUp ? FollowUpStatus::PENDING : null,
                'created_by' => $user->id,
            ]);
        });
    }

    /**
     * Edita lo permitido (regla 15, P-7): notas, persona contactada, próximo contacto, responsable y marcar el
     * seguimiento como hecho. Un seguimiento hecho no vuelve a pendiente ni cambia de fecha o responsable.
     *
     * @param  array<string, mixed>  $data  Validado por `UpdateCollectionActionRequest`.
     */
    public function update(CollectionAction $action, array $data, User $user): CollectionAction
    {
        return DB::transaction(function () use ($action, $data, $user) {
            $action = CollectionAction::whereKey($action->id)->lockForUpdate()->firstOrFail();
            $done = $action->follow_up_status === FollowUpStatus::DONE;

            foreach (['next_contact_date', 'assigned_to'] as $field) {
                if ($done && array_key_exists($field, $data)) {
                    throw ValidationException::withMessages([$field => 'El seguimiento ya está hecho: registre otra gestión para seguir el caso.']);
                }
            }

            $changes = array_intersect_key($data, array_flip(['contact_name', 'notes']));

            if (array_key_exists('next_contact_date', $data)) {
                if ($data['next_contact_date'] === null) {
                    // Sin próximo contacto no hay seguimiento (regla 12).
                    $changes += ['next_contact_date' => null, 'assigned_to' => null, 'follow_up_status' => null, 'reminded_at' => null];
                } else {
                    $changes += [
                        'next_contact_date' => $data['next_contact_date'],
                        'follow_up_status' => FollowUpStatus::PENDING,
                        'assigned_to' => $data['assigned_to'] ?? $action->assigned_to ?? $user->id,
                    ];

                    // Una fecha nueva vuelve a avisar (regla 14).
                    if ($action->next_contact_date?->toDateString() !== $data['next_contact_date']) {
                        $changes['reminded_at'] = null;
                    }
                }
            } elseif (array_key_exists('assigned_to', $data)) {
                if ($action->follow_up_status !== FollowUpStatus::PENDING) {
                    throw ValidationException::withMessages(['assigned_to' => 'Sin próximo contacto no hay responsable del seguimiento.']);
                }

                $changes['assigned_to'] = $data['assigned_to'] ?? $user->id;
            }

            if (! empty($data['follow_up_done'])) {
                $pending = ($changes['follow_up_status'] ?? $action->follow_up_status) === FollowUpStatus::PENDING;

                if (! $pending) {
                    throw ValidationException::withMessages(['follow_up_done' => 'La gestión no tiene un seguimiento pendiente.']);
                }

                $changes['follow_up_status'] = FollowUpStatus::DONE;
                $changes['follow_up_done_at'] = now();
                $changes['follow_up_done_by'] = $user->id;
            }

            $action->update($changes);

            return $action->fresh();
        });
    }

    /**
     * Recordatorio diario (regla 14): avisa al responsable de cada seguimiento pendiente cuya fecha llegó, una sola vez
     * por gestión. `reminded_at` se marca sin auditar: es una marca técnica, no un cambio de la gestión.
     */
    public function followUpReminders(): int
    {
        $sent = 0;
        $ids = CollectionAction::query()
            ->where('follow_up_status', FollowUpStatus::PENDING)
            ->whereNull('reminded_at')
            ->whereDate('next_contact_date', '<=', today()->toDateString())
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            $sent += DB::transaction(function () use ($id) {
                $action = CollectionAction::whereKey($id)->lockForUpdate()->first();

                if ($action === null || $action->follow_up_status !== FollowUpStatus::PENDING || $action->reminded_at !== null) {
                    return 0;
                }

                $this->internalNotifications->collectionFollowUp($action, $this->clientBalance($action->client_id));
                CollectionAction::whereKey($id)->update(['reminded_at' => now()]);

                return 1;
            });
        }

        return $sent;
    }

    /**
     * Saldo a hoy del cliente: la suma de `Invoice::balance()` de sus facturas emitidas, como las cuentas por cobrar.
     */
    public function clientBalance(int $clientId): string
    {
        return Invoice::where('client_id', $clientId)
            ->where('status', InvoiceStatus::ISSUED)
            ->with(['payments', 'creditNotes', 'withholdings', 'creditApplications', 'generatedCredits'])
            ->get()
            ->reduce(fn (string $sum, Invoice $invoice) => bcadd($sum, $invoice->balance(), 2), '0.00');
    }

    private function closePendingFollowUps(int $clientId, User $user): void
    {
        CollectionAction::where('client_id', $clientId)
            ->where('follow_up_status', FollowUpStatus::PENDING)
            ->lockForUpdate()
            ->get()
            ->each(fn (CollectionAction $pending) => $pending->update([
                'follow_up_status' => FollowUpStatus::DONE,
                'follow_up_done_at' => now(),
                'follow_up_done_by' => $user->id,
            ]));
    }
}
