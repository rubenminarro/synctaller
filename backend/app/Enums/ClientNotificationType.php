<?php

namespace App\Enums;

enum ClientNotificationType: string
{
    case BUDGET_SENT = 'budget_sent';
    case VEHICLE_READY = 'vehicle_ready';
    case INVOICE_DUE_SOON = 'invoice_due_soon';
    case INVOICE_OVERDUE = 'invoice_overdue';
    case MAINTENANCE_DUE_SOON = 'maintenance_due_soon';
    case MAINTENANCE_OVERDUE = 'maintenance_overdue';
    // Avisos de cobro a la aseguradora (M11, reglas 6.39).
    case INSURER_INVOICE_DUE_SOON = 'insurer_invoice_due_soon';
    case INSURER_INVOICE_OVERDUE = 'insurer_invoice_overdue';

    /**
     * Los avisos de cobro a la aseguradora; los demás son los del cliente.
     */
    public function isForInsurer(): bool
    {
        return in_array($this, [self::INSURER_INVOICE_DUE_SOON, self::INSURER_INVOICE_OVERDUE], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::INSURER_INVOICE_DUE_SOON => 'Factura por vencer (aseguradora)',
            self::INSURER_INVOICE_OVERDUE => 'Factura vencida (aseguradora)',
            self::BUDGET_SENT => 'Presupuesto enviado',
            self::VEHICLE_READY => 'Vehículo listo',
            self::INVOICE_DUE_SOON => 'Factura por vencer',
            self::INVOICE_OVERDUE => 'Factura vencida',
            self::MAINTENANCE_DUE_SOON => 'Mantenimiento próximo',
            self::MAINTENANCE_OVERDUE => 'Mantenimiento vencido',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
