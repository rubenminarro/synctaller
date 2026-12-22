import type { ComponentType } from 'react'
import {
  IconAddressBook,
  IconAlertTriangle,
  IconBox,
  IconBuildingBank,
  IconStack2,
  IconUserDollar,
  IconCashBanknote,
  IconBuildingWarehouse,
  IconCalendarStats,
  IconCar,
  IconCash,
  IconCashRegister,
  IconCoins,
  IconCreditCard,
  IconCreditCardPay,
  IconPhoneCall,
  IconCategory,
  IconChecklist,
  IconClipboardList,
  IconCoin,
  IconFileInvoice,
  IconFileText,
  IconHistory,
  IconHome,
  IconListCheck,
  IconListDetails,
  IconLockAccess,
  IconMail,
  IconReceipt,
  IconReportAnalytics,
  IconReportMoney,
  IconSettings,
  IconLayoutKanban,
  IconShieldCheck,
  IconShieldExclamation,
  IconShieldLock,
  IconShoppingCart,
  IconStethoscope,
  IconTool,
  IconTruck,
  IconTruckDelivery,
  IconUserCog,
  IconUsers,
  IconWallet,
  type IconProps,
} from '@tabler/icons-react'

export interface NavItem {
  label: string
  to: string
  icon: ComponentType<IconProps>
  /** Permiso del listado en el backend; con una lista alcanza con uno. Sin permiso: visible para todos. */
  permission?: string | string[]
}

export interface NavSection {
  title?: string
  items: NavItem[]
}

export const navigation: NavSection[] = [
  {
    items: [{ label: 'Inicio', to: '/', icon: IconHome }],
  },
  {
    title: 'Taller',
    items: [
      { label: 'Recepciones', to: '/receptions', icon: IconClipboardList, permission: 'receptions.index' },
      { label: 'Diagnósticos', to: '/diagnostics', icon: IconStethoscope, permission: 'diagnostics.index' },
      { label: 'Presupuestos', to: '/budgets', icon: IconFileText, permission: 'budgets.index' },
      { label: 'Órdenes de trabajo', to: '/work-orders', icon: IconTool, permission: 'work-orders.index' },
      { label: 'Siniestros', to: '/claims', icon: IconShieldCheck, permission: 'claims.index' },
      { label: 'Tablero de siniestros', to: '/claims/board', icon: IconLayoutKanban, permission: 'claim-stages.index' },
      { label: 'Excepciones internas', to: '/internal-exceptions', icon: IconShieldExclamation, permission: 'internal-exceptions.index' },
      { label: 'Entregas', to: '/vehicle-deliveries', icon: IconTruckDelivery, permission: 'vehicle-deliveries.index' },
      { label: 'Alertas de mantenimiento', to: '/maintenance/alerts', icon: IconAlertTriangle, permission: 'maintenance-alerts.index' },
    ],
  },
  {
    title: 'Clientes',
    items: [
      { label: 'Clientes', to: '/clients', icon: IconAddressBook, permission: 'clients.index' },
      { label: 'Vehículos', to: '/vehicles', icon: IconCar, permission: 'vehicles.index' },
      { label: 'Aseguradoras', to: '/insurers', icon: IconBuildingBank, permission: 'insurers.index' },
      { label: 'Avisos a clientes', to: '/client-notifications', icon: IconMail, permission: 'client-notifications.index' },
    ],
  },
  {
    title: 'Inventario',
    items: [
      { label: 'Repuestos', to: '/parts', icon: IconBox, permission: 'parts.index' },
      { label: 'Stock y movimientos', to: '/inventory', icon: IconBuildingWarehouse, permission: 'inventory.index' },
      { label: 'Proveedores', to: '/suppliers', icon: IconTruck, permission: 'suppliers.index' },
      { label: 'Compras', to: '/purchases', icon: IconShoppingCart, permission: 'purchases.index' },
    ],
  },
  {
    title: 'Caja',
    items: [
      { label: 'Facturas', to: '/invoices', icon: IconFileInvoice, permission: 'invoices.index' },
      { label: 'Anticipos', to: '/advance-invoices', icon: IconCashBanknote, permission: 'invoices.index' },
      { label: 'Cobros', to: '/payments', icon: IconCash, permission: 'payments.index' },
      { label: 'Lotes de pago', to: '/payment-batches', icon: IconStack2, permission: 'payment-batches.index' },
      { label: 'Saldos a favor', to: '/client-credits', icon: IconUserDollar, permission: 'client-credits.index' },
      { label: 'Acreditaciones', to: '/payment-settlements', icon: IconBuildingBank, permission: 'payment-settlements.index' },
      { label: 'Conciliaciones', to: '/bank-reconciliations', icon: IconListCheck, permission: 'bank-reconciliations.index' },
      { label: 'Cobranza', to: '/collections', icon: IconPhoneCall, permission: 'collection-actions.index' },
      { label: 'Resumen de caja', to: '/cash-summary', icon: IconReportMoney, permission: 'payments.summary' },
      { label: 'Sesiones de caja', to: '/cash-sessions', icon: IconCoins, permission: 'cash-sessions.index' },
      { label: 'Cajas', to: '/cash-registers', icon: IconCashRegister, permission: 'cash-registers.index' },
      { label: 'Cuentas bancarias', to: '/bank-accounts', icon: IconCreditCard, permission: 'bank-accounts.index' },
      { label: 'Procesadoras de tarjeta', to: '/card-processors', icon: IconCreditCardPay, permission: 'card-processors.index' },
      { label: 'Aprobaciones', to: '/operation-approvals', icon: IconChecklist, permission: 'operation-approvals.index' },
      { label: 'Pagos a proveedores', to: '/supplier-payments', icon: IconWallet, permission: 'supplier-payments.index' },
      { label: 'Resumen de egresos', to: '/supplier-payments/summary', icon: IconReportMoney, permission: 'supplier-payments.summary' },
      { label: 'Cuentas por pagar', to: '/accounts-payable', icon: IconReceipt, permission: 'accounts-payable.view' },
    ],
  },
  {
    title: 'Reportes',
    items: [
      {
        label: 'Reportes',
        to: '/reports',
        icon: IconReportAnalytics,
        permission: [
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
      },
      { label: 'Comisiones', to: '/commissions', icon: IconCoin, permission: 'mechanic-commissions.index' },
    ],
  },
  {
    title: 'Configuración',
    items: [
      { label: 'Mecánicos', to: '/mechanics', icon: IconUserCog, permission: 'mechanics.index' },
      { label: 'Servicios', to: '/services', icon: IconTool, permission: 'services.index' },
      { label: 'Marcas y modelos', to: '/brands', icon: IconCar, permission: ['brands.index', 'vehicle_models.index'] },
      { label: 'Ítems de checklist', to: '/checklists', icon: IconListCheck, permission: 'checklists.index' },
      {
        label: 'Ítems de diagnóstico',
        to: '/diagnostic-item-templates',
        icon: IconListDetails,
        permission: 'diagnostic-item-templates.index',
      },
      { label: 'Categorías de repuestos', to: '/part-categories', icon: IconCategory, permission: 'part-categories.index' },
      { label: 'Planes de mantenimiento', to: '/maintenance-plans', icon: IconCalendarStats, permission: 'maintenance-plans.index' },
      { label: 'Timbrados', to: '/invoice-stamps', icon: IconReceipt, permission: 'invoice-stamps.index' },
      { label: 'Usuarios', to: '/users', icon: IconUsers, permission: 'users.index' },
      { label: 'Roles', to: '/roles', icon: IconShieldLock, permission: 'roles.index' },
      { label: 'Autorizaciones', to: '/operation-policies', icon: IconLockAccess, permission: 'operation-policies.index' },
      { label: 'Auditoría', to: '/audit-logs', icon: IconHistory, permission: 'audit-logs.index' },
      { label: 'Configuración del sistema', to: '/system-settings', icon: IconSettings, permission: 'system-settings.update' },
    ],
  },
]

/** Secciones con solo los ítems que el usuario puede ver; las vacías se omiten. */
export function visibleNavigation(can: (permission: string | string[]) => boolean): NavSection[] {
  return navigation
    .map((section) => ({ ...section, items: section.items.filter((item) => !item.permission || can(item.permission)) }))
    .filter((section) => section.items.length > 0)
}
