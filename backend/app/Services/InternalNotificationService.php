<?php

namespace App\Services;

use App\Enums\BudgetStatus;
use App\Enums\InternalNotificationType;
use App\Enums\OperationApprovalStatus;
use App\Enums\SensitiveOperation;
use App\Models\Budget;
use App\Models\CollectionAction;
use App\Models\InvoiceStamp;
use App\Models\OperationApproval;
use App\Models\Part;
use App\Models\PaymentBatchSettlement;
use App\Models\PaymentSettlement;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderPart;
use App\Notifications\WorkshopNotification;
use App\Support\Decimal;
use App\Support\Format;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

/**
 * Avisos de la bandeja interna (FASE 23). Los destinatarios son los usuarios
 * de los roles configurados en config/notifications.php.
 */
class InternalNotificationService
{
    public function budgetDecided(Budget $budget): void
    {
        $budget->loadMissing('reception.vehicle');

        $approved = $budget->status === BudgetStatus::APPROVED;
        $plate = $budget->reception?->vehicle?->plate;
        $vehicle = $plate ? " (vehículo {$plate})" : '';

        $this->send(new WorkshopNotification(
            $approved ? InternalNotificationType::BUDGET_APPROVED : InternalNotificationType::BUDGET_REJECTED,
            $approved ? 'Presupuesto aprobado' : 'Presupuesto rechazado',
            $approved
                ? "El presupuesto {$budget->code}{$vehicle} fue aprobado: ya puede generarse la orden de trabajo."
                : "El presupuesto {$budget->code}{$vehicle} fue rechazado.",
            ['type' => 'budget', 'id' => $budget->id, 'code' => $budget->code]
        ));
    }

    public function workOrderCompleted(WorkOrder $workOrder): void
    {
        $this->send(new WorkshopNotification(
            InternalNotificationType::WORK_ORDER_COMPLETED,
            'Orden de trabajo completada',
            "La orden de trabajo {$workOrder->code} se completó y está lista para facturar.",
            ['type' => 'work_order', 'id' => $workOrder->id, 'code' => $workOrder->code]
        ));
    }

    /**
     * Línea de repuesto que quedó pendiente por falta de stock.
     */
    public function partOutOfStock(WorkOrderPart $line, Part $part): void
    {
        $workOrder = $line->workOrder;
        $quantity = rtrim(rtrim(Decimal::of($line->quantity, 3), '0'), '.');

        $this->send(new WorkshopNotification(
            InternalNotificationType::PART_OUT_OF_STOCK,
            'Repuesto sin stock',
            "La orden de trabajo {$workOrder->code} necesita {$quantity} {$part->unit->label()} de {$part->name} ({$part->sku}) y no hay stock disponible.",
            ['type' => 'work_order', 'id' => $workOrder->id, 'code' => $workOrder->code]
        ));
    }

    /**
     * Repuesto extra agregado a la OT: hay que consultar al cliente.
     */
    public function extraPartAwaitingApproval(WorkOrderPart $line, Part $part): void
    {
        $workOrder = $line->workOrder;
        $quantity = rtrim(rtrim(Decimal::of($line->quantity, 3), '0'), '.');

        $this->send(new WorkshopNotification(
            InternalNotificationType::EXTRA_PART_AWAITING_APPROVAL,
            'Repuesto extra pendiente de aprobación',
            "La orden de trabajo {$workOrder->code} agregó {$quantity} {$part->unit->label()} de {$part->name} ({$part->sku}), fuera del presupuesto. Registrá la respuesta del cliente.",
            ['type' => 'work_order', 'id' => $workOrder->id, 'code' => $workOrder->code]
        ));
    }

    /**
     * Resumen diario: un aviso por usuario y día.
     */
    public function accountsPayableOverdue(string $overdue, int $suppliersCount): int
    {
        $type = InternalNotificationType::ACCOUNTS_PAYABLE_OVERDUE;
        $amount = number_format((int) Decimal::round(Decimal::of($overdue, 2), 0), 0, ',', '.');

        $users = $this->recipients($type)->reject(
            fn (User $user) => $user->notifications()->where('type', $type->value)->whereDate('created_at', today())->exists()
        );

        Notification::send($users, new WorkshopNotification(
            $type,
            'Cuentas por pagar vencidas',
            "Hay compras vencidas con saldo por Gs. {$amount} con {$suppliersCount} proveedor(es).",
        ));

        return $users->count();
    }

    /**
     * FAC-02: timbrado activo que cruzó un umbral del taller (`expiry`: días al vencimiento; `usage`: porcentaje de uso).
     */
    public function invoiceStampAlert(InvoiceStamp $stamp, string $kind): void
    {
        $label = "{$stamp->stamp_number} ({$stamp->establishment}-{$stamp->expedition_point})";
        $days = $stamp->daysToExpiry();

        [$title, $message] = $kind === 'expiry'
            ? ['Timbrado por vencer', "El timbrado {$label} vence el {$stamp->valid_until->format('d/m/Y')}: "
                .($days === 0 ? 'hoy es su último día.' : "quedan {$days} día(s).")]
            : ['Timbrado por agotarse', "El timbrado {$label} usó el ".str_replace('.', ',', (string) $stamp->usagePercent())
                ." % de su numeración: quedan {$stamp->availableNumbers()} número(s)."];

        $this->send(new WorkshopNotification(
            InternalNotificationType::INVOICE_STAMP_ALERT,
            $title,
            $message,
            ['type' => 'invoice_stamp', 'id' => $stamp->id, 'code' => $stamp->stamp_number]
        ));
    }

    /**
     * SEG-04: a los usuarios que pueden aprobar, menos el solicitante (los elige `OperationPolicyService`).
     *
     * @param  Collection<int, User>  $approvers
     */
    public function operationApprovalRequested(OperationApproval $approval, User $requester, Collection $approvers): void
    {
        Notification::send($approvers, new WorkshopNotification(
            InternalNotificationType::OPERATION_APPROVAL_REQUESTED,
            'Solicitud pendiente de aprobación',
            "{$requester->first_name} {$requester->last_name} pidió {$approval->actionLabel()}. Necesita la aprobación de otro usuario.",
            ['type' => 'operation_approval', 'id' => $approval->id, 'code' => null]
        ));
    }

    /**
     * SEG-04: al solicitante, cuando otro usuario aprueba o rechaza su solicitud.
     */
    public function operationApprovalDecided(OperationApproval $approval): void
    {
        $approval->loadMissing(['requester', 'decider']);
        $decider = "{$approval->decider->first_name} {$approval->decider->last_name}";

        $approved = $approval->status === OperationApprovalStatus::APPROVED;
        $message = $approved
            ? "{$decider} aprobó {$approval->actionLabel()}."
            : "{$decider} rechazó {$approval->actionLabel()}: {$approval->decision_notes}";
        $title = match ($approval->operation) {
            SensitiveOperation::CASH_SESSION_DIFFERENCE => $approved ? 'Cierre de caja aprobado' : 'Cierre de caja rechazado',
            SensitiveOperation::SETTLEMENT_DIFFERENCE => $approved ? 'Acreditación aprobada' : 'Acreditación rechazada',
            default => $approved ? 'Anulación aprobada' : 'Anulación rechazada',
        };

        $approval->requester?->notify(new WorkshopNotification(
            InternalNotificationType::OPERATION_APPROVAL_DECIDED,
            $title,
            $message,
            ['type' => 'operation_approval', 'id' => $approval->id, 'code' => null]
        ));
    }

    /**
     * COB-06 (regla 14): llegó la fecha del próximo contacto de una gestión de cobranza. Va al responsable o, si no hay,
     * a quien la registró, con el saldo del cliente a hoy; el enlace lleva a la ficha del cliente.
     */
    public function collectionFollowUp(CollectionAction $action, string $balance): void
    {
        $action->loadMissing(['client.insurer', 'assignee', 'creator']);
        $client = $action->client;
        $date = $action->next_contact_date->format('d/m/Y');
        // ASE-02 (regla 12): la gestión de una aseguradora vigente enlaza a su ficha.
        $subject = $client->insurer
            ? ['type' => 'insurer', 'id' => $client->insurer->id, 'code' => $client->insurer->code]
            : ['type' => 'client', 'id' => $client->id, 'code' => null];

        ($action->assignee ?? $action->creator)?->notify(new WorkshopNotification(
            InternalNotificationType::COLLECTION_FOLLOW_UP,
            'Seguimiento de cobranza',
            "Contactar a {$client->display_name} (próximo contacto: {$date}). Saldo a hoy: ".Format::money($balance).'.',
            $subject
        ));
    }

    /**
     * CON-02a (regla 7, P-6): el dinero de un cobro no llegó. Avisa a quienes pueden anular el cobro (el administrador
     * y quien tenga `payments.cancel`), menos a quien registró el rechazo; el enlace lleva a la factura.
     */
    public function paymentSettlementRejected(PaymentSettlement $settlement, User $rejectedBy): void
    {
        $settlement->loadMissing('payment.invoice');
        $payment = $settlement->payment;
        $invoice = $payment->invoice;
        $document = $payment->receipt_number ? "El cobro con recibo {$payment->receipt_number}" : "El cobro de {$payment->method->label()}";

        $recipients = User::query()
            ->where(fn ($query) => $query
                ->whereHas('roles', fn ($roles) => $roles->where('name', 'administrador'))
                ->orWhere(fn ($users) => $users->permission('payments.cancel')))
            ->whereKeyNot($rejectedBy->id)
            ->get();

        Notification::send($recipients, new WorkshopNotification(
            InternalNotificationType::PAYMENT_SETTLEMENT_REJECTED,
            'Cobro no acreditado',
            "{$document} por ".Format::money((string) $payment->amount)." de la factura {$invoice->number} no se acreditó: {$settlement->rejection_reason}. La factura sigue figurando cobrada hasta que se anule el cobro.",
            ['type' => 'invoice', 'id' => $invoice->id, 'code' => $invoice->number]
        ));
    }

    /**
     * CON-03 (regla 13): la transferencia de un lote de pago no llegó. Avisa a quienes pueden anular el lote (el
     * administrador y quien tenga `payment-batches.cancel`), menos a quien registró el rechazo; el enlace lleva al lote.
     */
    public function paymentBatchSettlementRejected(PaymentBatchSettlement $settlement, User $rejectedBy): void
    {
        $settlement->loadMissing('batch.client');
        $batch = $settlement->batch;

        $recipients = User::query()
            ->where(fn ($query) => $query
                ->whereHas('roles', fn ($roles) => $roles->where('name', 'administrador'))
                ->orWhere(fn ($users) => $users->permission('payment-batches.cancel')))
            ->whereKeyNot($rejectedBy->id)
            ->get();

        Notification::send($recipients, new WorkshopNotification(
            InternalNotificationType::PAYMENT_SETTLEMENT_REJECTED,
            'Lote de pago no acreditado',
            "La transferencia del lote {$batch->code} de {$batch->client?->display_name} por ".Format::money((string) $batch->transfer_amount)
                ." no se acreditó: {$settlement->rejection_reason}. Sus facturas siguen figurando cobradas hasta que se anule el lote.",
            ['type' => 'payment_batch', 'id' => $batch->id, 'code' => $batch->code]
        ));
    }

    private function send(WorkshopNotification $notification): void
    {
        Notification::send($this->recipients($notification->type), $notification);
    }

    /**
     * Usuarios de los roles configurados (se ignoran los roles inexistentes).
     *
     * @return Collection<int, User>
     */
    private function recipients(InternalNotificationType $type): Collection
    {
        $roles = Role::where('guard_name', 'api')->whereIn('name', $type->recipientRoles())->pluck('name');

        return $roles->isEmpty() ? collect() : User::role($roles->all())->get();
    }
}
