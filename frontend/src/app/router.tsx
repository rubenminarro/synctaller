import type { ReactNode } from 'react'
import { createBrowserRouter, type RouteObject } from 'react-router-dom'
import { AppLayout } from '@/components/layout/AppLayout'
import { ProtectedRoute, RequirePermission } from '@/features/auth/guards'
import { LoginPage } from '@/features/auth/LoginPage'
import { AuditLogsPage } from '@/features/audit-logs/AuditLogsPage'
import { BrandsPage } from '@/features/brands/BrandsPage'
import { BudgetDetailPage } from '@/features/budgets/BudgetDetailPage'
import { BudgetsPage } from '@/features/budgets/BudgetsPage'
import { ChecklistsPage } from '@/features/checklists/ChecklistsPage'
import { ClaimDetailPage } from '@/features/claims/ClaimDetailPage'
import { ClaimStageBoardPage } from '@/features/claims/ClaimStageBoardPage'
import { ClaimsPage } from '@/features/claims/ClaimsPage'
import { ClientDetailPage } from '@/features/clients/ClientDetailPage'
import { ClientsPage } from '@/features/clients/ClientsPage'
import { CommissionsPage } from '@/features/commissions/CommissionsPage'
import { DeliveriesPage } from '@/features/deliveries/DeliveriesPage'
import { DeliveryDetailPage } from '@/features/deliveries/DeliveryDetailPage'
import { DiagnosticItemTemplatesPage } from '@/features/diagnostic-item-templates/DiagnosticItemTemplatesPage'
import { DiagnosticDetailPage } from '@/features/diagnostics/DiagnosticDetailPage'
import { DiagnosticsPage } from '@/features/diagnostics/DiagnosticsPage'
import { InsurerDetailPage } from '@/features/insurers/InsurerDetailPage'
import { InsurersPage } from '@/features/insurers/InsurersPage'
import { InternalExceptionsPage } from '@/features/internal-exceptions/InternalExceptionsPage'
import { InventoryPage } from '@/features/inventory/InventoryPage'
import { InvoiceStampsPage } from '@/features/invoice-stamps/InvoiceStampsPage'
import { InvoiceDetailPage } from '@/features/invoices/InvoiceDetailPage'
import { InvoicesPage } from '@/features/invoices/InvoicesPage'
import { AdvanceInvoicesPage } from '@/features/invoices/AdvanceInvoicesPage'
import { MaintenanceAlertsPage } from '@/features/maintenance/MaintenanceAlertsPage'
import { MaintenancePlansPage } from '@/features/maintenance/MaintenancePlansPage'
import { MechanicsPage } from '@/features/mechanics/MechanicsPage'
import { ClientNotificationsPage } from '@/features/notifications/ClientNotificationsPage'
import { NotificationsPage } from '@/features/notifications/NotificationsPage'
import { OperationApprovalsPage } from '@/features/operation-approvals/OperationApprovalsPage'
import { OperationPoliciesPage } from '@/features/operation-approvals/OperationPoliciesPage'
import { PartCategoriesPage } from '@/features/parts/PartCategoriesPage'
import { PartDetailPage } from '@/features/parts/PartDetailPage'
import { PartsPage } from '@/features/parts/PartsPage'
import { CashRegistersPage } from '@/features/cash-registers/CashRegistersPage'
import { BankAccountsPage } from '@/features/bank-accounts/BankAccountsPage'
import { BankReconciliationsPage } from '@/features/reconciliation/BankReconciliationsPage'
import { BankReconciliationDetailPage } from '@/features/reconciliation/BankReconciliationDetailPage'
import { CardProcessorsPage } from '@/features/card-processors/CardProcessorsPage'
import { PaymentSettlementsPage } from '@/features/payment-settlements/PaymentSettlementsPage'
import { PaymentBatchesPage } from '@/features/payment-batches/PaymentBatchesPage'
import { ClientCreditsPage } from '@/features/client-credits/ClientCreditsPage'
import { ClientCreditDetailPage } from '@/features/client-credits/ClientCreditDetailPage'
import { PaymentBatchDetailPage } from '@/features/payment-batches/PaymentBatchDetailPage'
import { PaymentBatchFormPage } from '@/features/payment-batches/PaymentBatchFormPage'
import { CashSessionsPage } from '@/features/cash-sessions/CashSessionsPage'
import { CollectionsPage } from '@/features/collections/CollectionsPage'
import { CashSummaryPage } from '@/features/payments/CashSummaryPage'
import { PaymentsPage } from '@/features/payments/PaymentsPage'
import { PreferencesPage } from '@/features/preferences/PreferencesPage'
import { AccountsPayablePage } from '@/features/purchases/AccountsPayablePage'
import { PurchaseDetailPage } from '@/features/purchases/PurchaseDetailPage'
import { PurchasesPage } from '@/features/purchases/PurchasesPage'
import { SupplierPaymentsPage } from '@/features/supplier-payments/SupplierPaymentsPage'
import { SupplierPaymentsSummaryPage } from '@/features/supplier-payments/SupplierPaymentsSummaryPage'
import { ReceptionDetailPage } from '@/features/receptions/ReceptionDetailPage'
import { ReceptionsPage } from '@/features/receptions/ReceptionsPage'
import { ReportsPage } from '@/features/reports/ReportsPage'
import { RolesPage } from '@/features/roles/RolesPage'
import { ServicesPage } from '@/features/services/ServicesPage'
import { SuppliersPage } from '@/features/suppliers/SuppliersPage'
import { SystemSettingsPage } from '@/features/system-settings/SystemSettingsPage'
import { UsersPage } from '@/features/users/UsersPage'
import { VehicleDetailPage } from '@/features/vehicle-history/VehicleDetailPage'
import { VehiclesPage } from '@/features/vehicles/VehiclesPage'
import { WorkOrderDetailPage } from '@/features/work-orders/WorkOrderDetailPage'
import { WorkOrdersPage } from '@/features/work-orders/WorkOrdersPage'
import { NotFoundPage } from '@/pages/ErrorPages'
import { HomePage } from '@/pages/HomePage'

/** Ruta de un módulo con su permiso de lectura (el backend lo vuelve a validar). */
function guarded(path: string, permission: string | string[], element: ReactNode): RouteObject {
  return { path, element: <RequirePermission permission={permission}>{element}</RequirePermission> }
}

// Rutas de los módulos.
const moduleRoutes: RouteObject[] = [
  guarded('receptions', 'receptions.index', <ReceptionsPage />),
  guarded('receptions/:id', 'receptions.show', <ReceptionDetailPage />),
  guarded('diagnostics', 'diagnostics.index', <DiagnosticsPage />),
  guarded('diagnostics/:id', 'diagnostics.show', <DiagnosticDetailPage />),
  guarded('budgets', 'budgets.index', <BudgetsPage />),
  guarded('budgets/:id', 'budgets.show', <BudgetDetailPage />),
  guarded('work-orders', 'work-orders.index', <WorkOrdersPage />),
  guarded('work-orders/:id', 'work-orders.show', <WorkOrderDetailPage />),
  guarded('vehicle-deliveries', 'vehicle-deliveries.index', <DeliveriesPage />),
  guarded('vehicle-deliveries/:id', 'vehicle-deliveries.show', <DeliveryDetailPage />),
  guarded('invoices', 'invoices.index', <InvoicesPage />),
  guarded('advance-invoices', 'invoices.index', <AdvanceInvoicesPage />),
  guarded('invoices/:id', 'invoices.show', <InvoiceDetailPage />),
  guarded('payments', 'payments.index', <PaymentsPage />),
  guarded('cash-summary', 'payments.summary', <CashSummaryPage />),
  // COB-01: cajas o puestos de cobro.
  guarded('cash-registers', 'cash-registers.index', <CashRegistersPage />),
  guarded('bank-accounts', 'bank-accounts.index', <BankAccountsPage />),
  guarded('bank-reconciliations', 'bank-reconciliations.index', <BankReconciliationsPage />),
  guarded('bank-reconciliations/:id', 'bank-reconciliations.index', <BankReconciliationDetailPage />),
  // CON-02b: procesadoras de tarjeta.
  guarded('card-processors', 'card-processors.index', <CardProcessorsPage />),
  // CON-02a: acreditación de los cobros.
  guarded('payment-settlements', 'payment-settlements.index', <PaymentSettlementsPage />),
  // CON-03: lotes de pago. "new" antes del detalle por id.
  guarded('payment-batches', 'payment-batches.index', <PaymentBatchesPage />),
  guarded('payment-batches/new', 'payment-batches.store', <PaymentBatchFormPage />),
  guarded('payment-batches/:id', 'payment-batches.show', <PaymentBatchDetailPage />),
  // COB-07 y COB-09: saldos a favor del cliente.
  guarded('client-credits', 'client-credits.index', <ClientCreditsPage />),
  guarded('client-credits/:id', 'client-credits.show', <ClientCreditDetailPage />),
  // COB-02 a COB-04: sesiones de caja, movimientos y cierre con arqueo.
  guarded('cash-sessions', 'cash-sessions.index', <CashSessionsPage />),
  guarded('collections', 'collection-actions.index', <CollectionsPage />),
  // SEG-04: bandeja de aprobaciones y políticas por operación.
  guarded('operation-approvals', 'operation-approvals.index', <OperationApprovalsPage />),
  guarded('operation-policies', 'operation-policies.index', <OperationPoliciesPage />),
  guarded('invoice-stamps', 'invoice-stamps.index', <InvoiceStampsPage />),
  guarded('purchases', 'purchases.index', <PurchasesPage />),
  guarded('purchases/:id', 'purchases.show', <PurchaseDetailPage />),
  guarded('supplier-payments', 'supplier-payments.index', <SupplierPaymentsPage />),
  guarded('supplier-payments/summary', 'supplier-payments.summary', <SupplierPaymentsSummaryPage />),
  guarded('accounts-payable', 'accounts-payable.view', <AccountsPayablePage />),
  guarded('clients', 'clients.index', <ClientsPage />),
  guarded('insurers', 'insurers.index', <InsurersPage />),
  guarded('insurers/:id', 'insurers.show', <InsurerDetailPage />),
  guarded('claims', 'claims.index', <ClaimsPage />),
  guarded('claims/board', 'claim-stages.index', <ClaimStageBoardPage />),
  guarded('claims/:id', 'claims.show', <ClaimDetailPage />),
  guarded('internal-exceptions', 'internal-exceptions.index', <InternalExceptionsPage />),
  guarded('client-notifications', 'client-notifications.index', <ClientNotificationsPage />),
  // Bandeja interna: sin permiso, cada usuario ve solo sus avisos.
  { path: 'notifications', element: <NotificationsPage /> },
  // Preferencias visuales: sin permiso, cada usuario cambia solo las suyas.
  { path: 'preferences', element: <PreferencesPage /> },
  guarded('system-settings', 'system-settings.update', <SystemSettingsPage />),
  guarded('clients/:id', 'clients.show', <ClientDetailPage />),
  guarded('vehicles', 'vehicles.index', <VehiclesPage />),
  guarded('vehicles/:id', 'vehicle-history.view', <VehicleDetailPage />),
  guarded('maintenance-plans', 'maintenance-plans.index', <MaintenancePlansPage />),
  guarded('maintenance/alerts', 'maintenance-alerts.index', <MaintenanceAlertsPage />),
  guarded('brands', ['brands.index', 'vehicle_models.index'], <BrandsPage />),
  guarded('checklists', 'checklists.index', <ChecklistsPage />),
  guarded('diagnostic-item-templates', 'diagnostic-item-templates.index', <DiagnosticItemTemplatesPage />),
  guarded('commissions', 'mechanic-commissions.index', <CommissionsPage />),
  guarded(
    'reports',
    [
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
    ],
    <ReportsPage />,
  ),
  guarded('services', 'services.index', <ServicesPage />),
  guarded('mechanics', 'mechanics.index', <MechanicsPage />),
  guarded('users', 'users.index', <UsersPage />),
  guarded('roles', 'roles.index', <RolesPage />),
  guarded('audit-logs', 'audit-logs.index', <AuditLogsPage />),
  guarded('part-categories', 'part-categories.index', <PartCategoriesPage />),
  guarded('suppliers', 'suppliers.index', <SuppliersPage />),
  guarded('parts', 'parts.index', <PartsPage />),
  guarded('parts/:id', 'parts.show', <PartDetailPage />),
  guarded('inventory', 'inventory.index', <InventoryPage />),
]

export const router = createBrowserRouter([
  { path: '/login', element: <LoginPage /> },
  {
    element: <ProtectedRoute />,
    children: [
      {
        element: <AppLayout />,
        children: [{ index: true, element: <HomePage /> }, ...moduleRoutes, { path: '*', element: <NotFoundPage /> }],
      },
    ],
  },
])
