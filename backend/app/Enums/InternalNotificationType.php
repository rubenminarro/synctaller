<?php

namespace App\Enums;

/**
 * Avisos de la bandeja interna (se guarda en notifications.type).
 */
enum InternalNotificationType: string
{
    case BUDGET_APPROVED = 'budget_approved';
    case BUDGET_REJECTED = 'budget_rejected';
    case WORK_ORDER_COMPLETED = 'work_order_completed';
    case PART_OUT_OF_STOCK = 'part_out_of_stock';
    case EXTRA_PART_AWAITING_APPROVAL = 'extra_part_awaiting_approval';
    case ACCOUNTS_PAYABLE_OVERDUE = 'accounts_payable_overdue';
    case INVOICE_STAMP_ALERT = 'invoice_stamp_alert';
    // SEG-04: van por permiso (quien puede aprobar) y al solicitante, no por rol.
    case OPERATION_APPROVAL_REQUESTED = 'operation_approval_requested';
    case OPERATION_APPROVAL_DECIDED = 'operation_approval_decided';
    // COB-06: va al responsable del seguimiento, no por rol.
    case COLLECTION_FOLLOW_UP = 'collection_follow_up';
    // CON-02a: va por permiso (quien puede anular el cobro), no por rol.
    case PAYMENT_SETTLEMENT_REJECTED = 'payment_settlement_rejected';

    public function label(): string
    {
        return match ($this) {
            self::COLLECTION_FOLLOW_UP => 'Seguimiento de cobranza',
            self::PAYMENT_SETTLEMENT_REJECTED => 'Cobro no acreditado',
            self::OPERATION_APPROVAL_REQUESTED => 'Solicitud pendiente de aprobación',
            self::OPERATION_APPROVAL_DECIDED => 'Solicitud de aprobación decidida',
            self::BUDGET_APPROVED => 'Presupuesto aprobado',
            self::BUDGET_REJECTED => 'Presupuesto rechazado',
            self::WORK_ORDER_COMPLETED => 'Orden de trabajo completada',
            self::PART_OUT_OF_STOCK => 'Repuesto sin stock',
            self::EXTRA_PART_AWAITING_APPROVAL => 'Repuesto extra pendiente de aprobación',
            self::ACCOUNTS_PAYABLE_OVERDUE => 'Cuentas por pagar vencidas',
            self::INVOICE_STAMP_ALERT => 'Timbrado por vencer o agotarse',
        };
    }

    /**
     * Roles que reciben el aviso (config/notifications.php).
     *
     * @return string[]
     */
    public function recipientRoles(): array
    {
        return config("notifications.internal_recipients.{$this->value}", []);
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
