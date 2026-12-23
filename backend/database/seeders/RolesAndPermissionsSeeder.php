<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $admin = Role::firstOrCreate([
            'name' => 'administrador',
            'guard_name' => 'api',
        ]);

        $mecanico = Role::firstOrCreate([
            'name' => 'mechanic',
            'guard_name' => 'api',
        ]);

        $permissions = [

            /* users permissions */
            'users.index',
            'users.store',
            'users.show',
            'users.update',
            'users.destroy',

            /* permissions permissions */
            'permissions.index',
            'permissions.store',
            'permissions.show',
            'permissions.update',
            'permissions.destroy',

            /* roles permissions */
            'roles.index',
            'roles.store',
            'roles.show',
            'roles.update',
            'roles.destroy',
            'roles.permissions-grouped-by-module',

            /* clients permissions */
            'clients.index',
            'clients.store',
            'clients.show',
            'clients.update',
            'clients.destroy',
            /* COB-05: estado de cuenta del cliente (matriz de permisos, "Fase 2A"). En los talleres existentes, migración 000095 */
            'clients.statement',
            /* COB-06: gestiones de cobranza (matriz de permisos, "Fase 2A"). En los talleres existentes, migración 000097 */
            'collection-actions.index',
            'collection-actions.store',
            'collection-actions.update',

            /* brand permissions */
            'brands.index',
            'brands.store',
            'brands.show',
            'brands.update',
            'brands.destroy',

            /* vehicle model permissions */
            'vehicle_models.index',
            'vehicle_models.store',
            'vehicle_models.show',
            'vehicle_models.update',
            'vehicle_models.destroy',

            /* vehicle permissions */
            'vehicles.index',
            'vehicles.store',
            'vehicles.show',
            'vehicles.update',
            'vehicles.destroy',

            /* checklist permissions */
            'checklists.index',
            'checklists.store',
            'checklists.show',
            'checklists.update',
            'checklists.destroy',

            /* reception permissions */
            'receptions.index',
            'receptions.store',
            'receptions.show',
            'receptions.update',
            'receptions.destroy',
            'receptions.cancel',

            /* reception checklist permissions */
            'reception-check-lists.show',
            'reception-check-lists.update',

            /* reception photo permissions */
            'receptions-photos.index',
            'receptions-photos.store',
            'receptions-photos.update',
            'receptions-photos.destroy',

            /* diagnostic permissions */
            'diagnostics.index',
            'diagnostics.store',
            'diagnostics.show',
            'diagnostics.update',
            'diagnostics.destroy',

            /* diagnostic item permissions */
            'diagnostic-items.index',
            'diagnostic-items.store',
            'diagnostic-items.show',
            'diagnostic-items.update',
            'diagnostic-items.destroy',

            /* diagnostic item photo permissions */
            'diagnostic-item-photos.index',
            'diagnostic-item-photos.store',
            'diagnostic-item-photos.update',
            'diagnostic-item-photos.destroy',

            /* diagnostic item catalog permissions */
            'diagnostic-item-templates.index',
            'diagnostic-item-templates.store',
            'diagnostic-item-templates.show',
            'diagnostic-item-templates.update',
            'diagnostic-item-templates.destroy',
            'diagnostic-item-templates.change-status',

            /* insurer permissions */
            'insurers.index',
            'insurers.store',
            'insurers.show',
            'insurers.update',
            'insurers.destroy',
            'insurers.change-status',
            'insurers.statement',

            /* claim permissions */
            'claims.index',
            'claims.store',
            'claims.show',
            'claims.update',
            'claims.cancel',
            /* SIN-02: etapas del siniestro (matriz de permisos, "Fase 4"). En los talleres existentes, migración 000100 */
            'claim-stages.index',
            'claim-stages.store',
            'claim-stages.update',
            /* SIN-03: requisitos de las aseguradoras (matriz de permisos, "Fase 4"). En los talleres existentes, migración 000102 */
            'insurer-requirements.index',
            'insurer-requirements.store',
            'insurer-requirements.update',
            'insurer-requirements.destroy',

            /* claim document permissions (destroy: solo administrador) */
            'claim-documents.index',
            'claim-documents.store',
            'claim-documents.download',
            'claim-documents.destroy',

            /* insurer authorization permissions (M6) */
            'insurer-authorizations.index',
            'insurer-authorizations.store',
            'insurer-authorizations.show',

            /* internal exception permissions (M7) */
            'internal-exceptions.index',
            'internal-exceptions.grant',
            'internal-exceptions.show',

            /* work order allocation permissions (M8) */
            'work-order-allocations.index',
            'work-order-allocations.store',
            'work-order-allocations.show',
            'work-order-allocations.update',
            'work-order-allocations.confirm',
            'work-order-allocations.destroy',

            /* budget permissions */
            'budgets.index',
            'budgets.store',
            'budgets.show',
            'budgets.update',
            'budgets.destroy',
            'budgets.send',
            'budgets.approve',
            'budgets.reject',
            'budgets.cancel',
            'budgets.reopen',

            /* budget item permissions */
            'budget-items.index',
            'budget-items.store',
            'budget-items.show',
            'budget-items.update',
            'budget-items.destroy',

            /* mechanic permissions */
            'mechanics.index',
            'mechanics.store',
            'mechanics.show',
            'mechanics.update',
            'mechanics.destroy',

            /* work order permissions */
            'work-orders.index',
            'work-orders.store',
            'work-orders.show',
            'work-orders.update',
            'work-orders.start',
            'work-orders.pause',
            'work-orders.resume',
            'work-orders.complete',
            'work-orders.cancel',
            'work-orders.view-economics',

            /* work order item permissions */
            'work-order-items.start',
            'work-order-items.complete',
            'work-order-items.cancel',

            /* work order part permissions */
            'work-order-parts.index',
            'work-order-parts.store',
            'work-order-parts.update',
            'work-order-parts.reserve',
            'work-order-parts.consume',
            'work-order-parts.return',
            'work-order-parts.cancel',
            'work-order-parts.approve',

            /* part category permissions */
            'part-categories.index',
            'part-categories.store',
            'part-categories.show',
            'part-categories.update',
            'part-categories.destroy',

            /* supplier permissions */
            'suppliers.index',
            'suppliers.store',
            'suppliers.show',
            'suppliers.update',
            'suppliers.destroy',

            /* part permissions */
            'parts.index',
            'parts.store',
            'parts.show',
            'parts.update',
            'parts.destroy',
            'parts.change-status',
            'parts.manage-suppliers',

            /* service catalog permissions */
            'service-categories.index',
            'services.index',
            'services.store',
            'services.show',
            'services.update',
            'services.destroy',
            'services.change-status',

            /* work order item mechanics / commissions */
            'work-order-item-mechanics.index',
            'work-order-item-mechanics.sync',
            'work-order-item-mechanics.log-hours',
            'work-order-item-mechanics.log-hours-any',
            'mechanic-commissions.index',
            'mechanic-commissions.view-all',
            'mechanic-commissions.settle',

            /* invoicing permissions */
            'invoice-stamps.index',
            'invoice-stamps.store',
            'invoice-stamps.update',
            'invoices.index',
            'invoices.show',
            'invoices.store',
            'invoices.update',
            'invoices.issue',
            'invoices.cancel',

            /* invoice credit note permissions (P10; se consultan con invoices.show) */
            'invoice-credit-notes.store',
            'invoice-credit-notes.cancel',

            /* FAC-03: verificación y adjuntos de la nota (matriz de permisos). En los talleres existentes, migración 000086 */
            'invoice-credit-notes.verify',
            'credit-note-documents.store',
            'credit-note-documents.download',
            'credit-note-documents.destroy',

            /* FAC-06: historial de la factura (matriz de permisos). En los talleres existentes, migración 000087 */
            'invoices.history',

            /* invoice withholding permissions (M12; se consultan con invoices.show) */
            'invoice-withholdings.store',
            'invoice-withholdings.cancel',
            'invoices.destroy',

            /* payment permissions */
            'payments.index',
            'payments.show',
            'payments.store',
            'payments.cancel',
            'payments.summary',

            /* COB-01: cajas y usuarios autorizados (matriz de permisos, "Fase 2A"). En los talleres existentes, migración 000090 */
            'cash-registers.index',
            'cash-registers.show',
            'cash-registers.store',
            'cash-registers.update',
            'cash-registers.destroy',

            /* CON-01: cuentas bancarias del taller (matriz de permisos, "Fase 3"). En los talleres existentes, migración 000104 */
            'bank-accounts.index',
            'bank-accounts.show',
            'bank-accounts.store',
            'bank-accounts.update',
            'bank-accounts.destroy',

            /* CON-02a: acreditación de los cobros (matriz de permisos, "Fase 3"). En los talleres existentes, migración 000106 */
            'payment-settlements.index',
            'payment-settlements.show',
            'payment-settlements.confirm',
            'payment-settlements.reject',
            'payment-settlements.cancel',
            'payment-settlements.approve-difference',

            /* CON-02b: procesadoras de tarjeta (P-3 del diseño de CON-02). En los talleres existentes, migración 000109 */
            'card-processors.index',
            'card-processors.show',
            'card-processors.store',
            'card-processors.update',
            'card-processors.destroy',

            /* CON-03: lotes de pago (matriz de permisos, "Fase 3"). En los talleres existentes, migración 000111 */
            'payment-batches.index',
            'payment-batches.show',
            'payment-batches.store',
            'payment-batches.cancel',
            'payment-batches.approve-cancel',

            /* COB-07 y COB-09: saldos a favor, aplicaciones y devoluciones (matriz de permisos, "Fase 2B"). En los talleres existentes, migración 000116 */
            'client-credits.index',
            'client-credits.show',
            'client-credits.apply',
            'client-credits.refund',
            'client-credits.cancel',
            'client-credits.approve-cancel',
            'client-refunds.approve',

            /* CON-04: conciliación contra el extracto (matriz de permisos, "Fase 3"). En los talleres existentes, migración 000113 */
            'bank-reconciliations.index',
            'bank-reconciliations.store',
            'bank-reconciliations.cancel',

            /* COB-02 a COB-04: sesiones y movimientos de caja. En los talleres existentes, migración 000094 */
            'cash-sessions.index',
            'cash-sessions.show',
            'cash-sessions.open',
            'cash-sessions.close',
            'cash-movements.store',
            'cash-movements.cancel',

            /* vehicle delivery permissions */
            'vehicle-deliveries.index',
            'vehicle-deliveries.show',
            'vehicle-deliveries.store',
            'vehicle-deliveries.cancel',

            /* vehicle history permissions */
            'vehicle-history.view',

            /* preventive maintenance permissions */
            'maintenance-plans.index',
            'maintenance-plans.show',
            'maintenance-plans.store',
            'maintenance-plans.update',
            'maintenance-plans.destroy',
            'vehicle-maintenances.index',
            'vehicle-maintenances.record',
            'vehicle-maintenances.configure',
            'maintenance-alerts.index',

            /* dashboard and report permissions */
            'dashboard.view',
            'reports.sales',
            'reports.budgets',
            'reports.profitability',
            'reports.productivity',
            'reports.inventory',
            'reports.clients',
            'reports.receivables',
            'reports.claims',
            'reports.issuer-snapshots',
            'reports.settlements',
            'reports.insurers',

            /* inventory permissions */
            'inventory.index',
            'inventory.show',
            'inventory.entry',
            'inventory.exit',
            'inventory.adjust',

            /* purchase permissions */
            'purchases.index',
            'purchases.show',
            'purchases.store',
            'purchases.update',
            'purchases.destroy',
            'purchases.receive',
            'purchases.cancel',

            /* supplier payment permissions */
            'supplier-payments.index',
            'supplier-payments.show',
            'supplier-payments.store',
            'supplier-payments.cancel',
            'supplier-payments.summary',
            'accounts-payable.view',

            /* client notification permissions */
            'client-notifications.index',
            'client-notifications.show',
            'client-notifications.resend',

            /* audit permissions (solo administrador) */
            'audit-logs.index',
            'audit-logs.show',

            /* system settings permissions (solo administrador): logo del sistema */
            'system-settings.update',

            /*
             * SEG-04, autorización adicional (solo administrador, matriz de permisos). Los de la Fase 2B
             * (client-refunds.approve, client-credits.approve-cancel) están con los saldos a favor, más arriba. En los
             * talleres existentes los crea la migración 000081; cash-sessions.approve-difference, la 000094 (COB-04).
             */
            'operation-policies.index',
            'operation-policies.update',
            'operation-approvals.index',
            'operation-approvals.show',
            'invoices.approve-cancel',
            'payments.approve-cancel',
            'invoice-credit-notes.approve-cancel',
            'invoice-withholdings.approve-cancel',
            'cash-sessions.approve-difference',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'api']);
        }

        $admin->syncPermissions(
            Permission::where('guard_name', 'api')->get()
        );

        $mechanicPermissions = [
            'vehicles.index',
            'vehicles.show',

            'receptions.index',
            'receptions.show',
            'receptions.update',

            'reception-check-lists.show',
            'reception-check-lists.update',

            'receptions-photos.index',
            'receptions-photos.store',
            'receptions-photos.destroy',

            'diagnostics.index',
            'diagnostics.store',
            'diagnostics.show',
            'diagnostics.update',

            'diagnostic-items.index',
            'diagnostic-items.store',
            'diagnostic-items.show',
            'diagnostic-items.update',
            'diagnostic-items.destroy',

            'diagnostic-item-photos.index',
            'diagnostic-item-photos.store',
            'diagnostic-item-photos.update',
            'diagnostic-item-photos.destroy',

            'diagnostic-item-templates.index',
            'diagnostic-item-templates.show',

            'work-orders.index',
            'work-orders.show',

            'work-orders.start',
            'work-orders.pause',
            'work-orders.resume',
            'work-orders.complete',

            'work-order-items.start',
            'work-order-items.complete',

            'work-order-parts.index',
            'work-order-parts.consume',
            'work-order-parts.return',

            'service-categories.index',
            'services.index',
            'services.show',

            'work-order-item-mechanics.index',
            'work-order-item-mechanics.log-hours',
            'mechanic-commissions.index',

            'parts.index',
            'parts.show',

            'part-categories.index',

            'inventory.index',
            'inventory.show',

            'vehicle-history.view',

            'maintenance-plans.index',
            'vehicle-maintenances.index',

            'dashboard.view',

        ];

        $mecanico->syncPermissions(
            Permission::where('guard_name', 'api')->whereIn('name', $mechanicPermissions)->get()
        );

        foreach (self::workshopRoles() as $name => $role) {
            Role::firstOrCreate(
                ['name' => $name, 'guard_name' => 'api'],
                ['description' => $role['description']]
            )->syncPermissions(
                Permission::where('guard_name', 'api')->whereIn('name', $role['permissions'])->get()
            );
        }
    }

    /**
     * Roles del taller además de administrador y mecánico. Lo que queda solo
     * para el administrador: usuarios/roles/permisos, ver costos y margen
     * (work-orders.view-economics), liquidar comisiones, anular entregas,
     * gestionar timbrados y, desde SEG-02 (docs/matriz-permisos.md), anular
     * los documentos financieros: el rol que registra no recibe su *.cancel.
     *
     * @return array<string, array{description: string, permissions: string[]}>
     */
    public static function workshopRoles(): array
    {
        return [
            'recepcionista' => [
                'description' => 'Recepción y atención al cliente',
                'permissions' => [
                    'clients.index', 'clients.store', 'clients.show', 'clients.update',
                    'brands.index', 'brands.show',
                    'vehicle_models.index', 'vehicle_models.show',
                    'vehicles.index', 'vehicles.store', 'vehicles.show', 'vehicles.update',
                    'checklists.index', 'checklists.show',
                    'receptions.index', 'receptions.store', 'receptions.show', 'receptions.update', 'receptions.destroy',
                    'receptions.cancel',
                    'reception-check-lists.show', 'reception-check-lists.update',
                    'receptions-photos.index', 'receptions-photos.store', 'receptions-photos.update', 'receptions-photos.destroy',
                    'diagnostics.index', 'diagnostics.show',
                    'diagnostic-items.index', 'diagnostic-items.show',
                    'diagnostic-item-photos.index',
                    'budgets.index', 'budgets.store', 'budgets.show', 'budgets.update', 'budgets.destroy',
                    'budgets.send', 'budgets.approve', 'budgets.reject', 'budgets.cancel', 'budgets.reopen',
                    'budget-items.index', 'budget-items.store', 'budget-items.show', 'budget-items.update', 'budget-items.destroy',
                    'service-categories.index', 'services.index', 'services.show',
                    'parts.index', 'parts.show', 'part-categories.index', 'inventory.index',
                    'work-orders.index', 'work-orders.show',
                    'work-order-parts.index', 'work-order-parts.approve',
                    'invoices.index', 'invoices.show',
                    'vehicle-deliveries.index', 'vehicle-deliveries.show', 'vehicle-deliveries.store',
                    'vehicle-history.view',
                    'maintenance-plans.index', 'maintenance-plans.show',
                    'vehicle-maintenances.index', 'vehicle-maintenances.record', 'maintenance-alerts.index',
                    'client-notifications.index', 'client-notifications.show', 'client-notifications.resend',
                    'insurers.index', 'insurers.store', 'insurers.show', 'insurers.update', 'insurers.destroy', 'insurers.change-status',
                    'claims.index', 'claims.store', 'claims.show', 'claims.update', 'claims.cancel',
                    'claim-stages.index', 'claim-stages.store', 'claim-stages.update',
                    'insurer-requirements.index', 'insurer-requirements.store', 'insurer-requirements.update', 'insurer-requirements.destroy',
                    'claim-documents.index', 'claim-documents.store', 'claim-documents.download',
                    'insurer-authorizations.index', 'insurer-authorizations.store', 'insurer-authorizations.show',
                    'work-order-allocations.index', 'work-order-allocations.show',
                    'dashboard.view', 'reports.budgets',
                ],
            ],
            'jefe-taller' => [
                'description' => 'Organiza y controla el trabajo del taller',
                'permissions' => [
                    'clients.index', 'clients.show',
                    'vehicles.index', 'vehicles.show',
                    'receptions.index', 'receptions.show', 'receptions.update',
                    'reception-check-lists.show', 'reception-check-lists.update',
                    'receptions-photos.index',
                    'diagnostics.index', 'diagnostics.store', 'diagnostics.show', 'diagnostics.update', 'diagnostics.destroy',
                    'diagnostic-items.index', 'diagnostic-items.store', 'diagnostic-items.show', 'diagnostic-items.update', 'diagnostic-items.destroy',
                    'diagnostic-item-photos.index', 'diagnostic-item-photos.store', 'diagnostic-item-photos.update', 'diagnostic-item-photos.destroy',
                    'diagnostic-item-templates.index', 'diagnostic-item-templates.store', 'diagnostic-item-templates.show',
                    'diagnostic-item-templates.update', 'diagnostic-item-templates.destroy', 'diagnostic-item-templates.change-status',
                    'budgets.index', 'budgets.show', 'budget-items.index', 'budget-items.show',
                    'mechanics.index', 'mechanics.show',
                    'work-orders.index', 'work-orders.store', 'work-orders.show', 'work-orders.update',
                    'work-orders.start', 'work-orders.pause', 'work-orders.resume', 'work-orders.complete', 'work-orders.cancel',
                    'work-order-items.start', 'work-order-items.complete', 'work-order-items.cancel',
                    'work-order-parts.index', 'work-order-parts.store', 'work-order-parts.update', 'work-order-parts.reserve',
                    'work-order-parts.consume', 'work-order-parts.return', 'work-order-parts.cancel',
                    'work-order-parts.approve',
                    'work-order-item-mechanics.index', 'work-order-item-mechanics.sync',
                    'work-order-item-mechanics.log-hours', 'work-order-item-mechanics.log-hours-any',
                    'mechanic-commissions.index', 'mechanic-commissions.view-all',
                    'service-categories.index', 'services.index', 'services.show',
                    'parts.index', 'parts.show', 'part-categories.index',
                    'inventory.index', 'inventory.show',
                    'purchases.index', 'purchases.show',
                    'supplier-payments.index', 'supplier-payments.show', 'accounts-payable.view',
                    'vehicle-deliveries.index', 'vehicle-deliveries.show',
                    'vehicle-history.view',
                    'maintenance-plans.index', 'maintenance-plans.show',
                    'vehicle-maintenances.index', 'vehicle-maintenances.record', 'vehicle-maintenances.configure',
                    'maintenance-alerts.index',
                    'insurers.index', 'insurers.show',
                    'claims.index', 'claims.store', 'claims.show', 'claims.update', 'claims.cancel',
                    'claim-stages.index', 'claim-stages.store', 'claim-stages.update',
                    'insurer-requirements.index',
                    'claim-documents.index', 'claim-documents.store', 'claim-documents.download',
                    'insurer-authorizations.index', 'insurer-authorizations.store', 'insurer-authorizations.show',
                    'internal-exceptions.index', 'internal-exceptions.grant', 'internal-exceptions.show',
                    'work-order-allocations.index', 'work-order-allocations.show',
                    'dashboard.view', 'reports.productivity',
                ],
            ],
            'cajero' => [
                'description' => 'Facturación, cobros y caja',
                'permissions' => [
                    'clients.index', 'clients.show', 'clients.statement',
                    'collection-actions.index', 'collection-actions.store', 'collection-actions.update',
                    'budgets.index', 'budgets.show',
                    'work-orders.index', 'work-orders.show',
                    'invoice-stamps.index',
                    'invoices.index', 'invoices.show', 'invoices.store', 'invoices.update',
                    'invoices.issue', 'invoices.destroy',
                    'invoice-credit-notes.store',
                    'credit-note-documents.store', 'credit-note-documents.download',
                    'invoice-withholdings.store',
                    'invoices.history',
                    'payments.index', 'payments.show', 'payments.store', 'payments.summary',
                    'cash-registers.index', 'cash-registers.show',
                    'bank-accounts.index', 'bank-accounts.show',
                    'payment-settlements.index', 'payment-settlements.show', 'payment-settlements.confirm', 'payment-settlements.reject',
                    'card-processors.index', 'card-processors.show',
                    'payment-batches.index', 'payment-batches.show', 'payment-batches.store',
                    'client-credits.index', 'client-credits.show', 'client-credits.apply', 'client-credits.refund',
                    'bank-reconciliations.index', 'bank-reconciliations.store',
                    'cash-sessions.index', 'cash-sessions.show', 'cash-sessions.open', 'cash-sessions.close',
                    'cash-movements.store',
                    'purchases.index', 'purchases.show',
                    'supplier-payments.index', 'supplier-payments.show', 'supplier-payments.store',
                    'supplier-payments.summary', 'accounts-payable.view',
                    'vehicle-deliveries.index', 'vehicle-deliveries.show',
                    'vehicle-history.view',
                    'client-notifications.index', 'client-notifications.show', 'client-notifications.resend',
                    'insurers.index', 'insurers.show', 'insurers.statement',
                    'claims.index', 'claims.show',
                    'claim-stages.index', 'insurer-requirements.index',
                    'claim-documents.index', 'claim-documents.download',
                    'insurer-authorizations.index', 'insurer-authorizations.show',
                    'internal-exceptions.index', 'internal-exceptions.show',
                    'work-order-allocations.index', 'work-order-allocations.store', 'work-order-allocations.show',
                    'work-order-allocations.update', 'work-order-allocations.confirm', 'work-order-allocations.destroy',
                    'dashboard.view', 'reports.sales', 'reports.clients', 'reports.receivables', 'reports.claims',
                    'reports.settlements', 'reports.insurers',
                ],
            ],
            'deposito' => [
                'description' => 'Repuestos, proveedores e inventario',
                'permissions' => [
                    'part-categories.index', 'part-categories.store', 'part-categories.show',
                    'part-categories.update', 'part-categories.destroy',
                    'suppliers.index', 'suppliers.store', 'suppliers.show', 'suppliers.update', 'suppliers.destroy',
                    'parts.index', 'parts.store', 'parts.show', 'parts.update', 'parts.destroy',
                    'parts.change-status', 'parts.manage-suppliers',
                    'inventory.index', 'inventory.show', 'inventory.entry', 'inventory.exit', 'inventory.adjust',
                    'purchases.index', 'purchases.show', 'purchases.store', 'purchases.update', 'purchases.destroy',
                    'purchases.receive',
                    'supplier-payments.index', 'supplier-payments.show', 'accounts-payable.view',
                    'work-orders.index', 'work-orders.show',
                    'work-order-parts.index', 'work-order-parts.store', 'work-order-parts.update', 'work-order-parts.reserve',
                    'work-order-parts.consume', 'work-order-parts.return', 'work-order-parts.cancel',
                    'vehicle-history.view',
                    'dashboard.view', 'reports.inventory',
                ],
            ],
        ];
    }
}
