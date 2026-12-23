import type { BudgetStatus } from '@/features/budgets/api'
import type { InvoiceCondition } from '@/features/invoices/api'
import type { CashSummary } from '@/features/payments/api'
import { downloadFile, getData } from '@/services/api'

interface Period {
  date_from: string
  date_to: string
}

/** `GET /dashboard`: el bloque taller siempre; el resto según el permiso de su reporte. Mes en curso. */
export interface Dashboard {
  workshop: {
    vehicles_in_shop: number
    open_work_orders: { pending: number; in_progress: number; paused: number }
    completed_this_month: number
  }
  /** Con IVA. */
  sales?: { invoiced_this_month: string; collected_this_month: string; receivables: string }
  budgets?: { awaiting_response: number; awaiting_response_total: string; approval_rate_this_month: string | null }
  /** Sin IVA. */
  profitability?: { gross_margin_this_month: string; margin_percentage_this_month: string | null }
  productivity?: { jobs_completed_this_month: number }
  inventory?: { stock_value: string; below_minimum: number }
  maintenance?: { overdue: number; due_soon: number }
}

/** Facturas emitidas por fecha de emisión (con IVA) y cobros del período. */
export interface SalesReport {
  period: Period
  totals: {
    invoices_count: number
    total: string
    exempt: string
    taxed_5: string
    taxed_10: string
    iva_5: string
    iva_10: string
    discount: string
    average_ticket: string
  }
  /** `period` es `YYYY-MM-DD` o `YYYY-MM` según `group_by`. */
  by_period: { period: string; invoices_count: number; total: string }[]
  by_condition: { condition: InvoiceCondition; invoices_count: number; total: string }[]
  collected: Pick<CashSummary, 'total' | 'payments_count' | 'by_method'>
  cancelled: { invoices_count: number; total: string }
  /** Notas de crédito registradas en el período, por su fecha (P10). `totals.total` sigue siendo lo emitido. */
  credit_notes?: { credit_notes_count: number; total: string; iva_5: string; iva_10: string }
  /** Emitido menos lo acreditado en el período. */
  net_total?: string
  /** Retenciones de IVA o renta registradas en el período, por su fecha (M12). No son cobros de caja. */
  withholdings?: { withholdings_count: number; total: string; vat: string; income: string }
}

/** Presupuestos creados en el período, por su estado actual. */
export interface BudgetsReport {
  period: Period
  budgets_count: number
  total: string
  by_status: { status: BudgetStatus; budgets_count: number; total: string }[]
  /** Aprobados / (aprobados + rechazados); null sin respuestas. */
  approval_rate: string | null
}

interface MarginRow {
  work_order_id: number
  work_order_code: string | null
  sale_total: string
  gross_margin: string
  margin_percentage: string
  is_cost_complete: boolean
}

/** Cierres económicos del período (sin IVA). */
export interface ProfitabilityReport {
  period: Period
  totals: {
    work_orders_count: number
    sale_labor: string
    sale_parts: string
    sale_total: string
    cost_parts: string
    cost_labor: string
    commission_total: string
    cost_total: string
    gross_margin: string
    margin_percentage: string | null
    incomplete_cost_count: number
  }
  lowest_margin: MarginRow[]
  highest_margin: MarginRow[]
}

/** Por mecánico, sobre las OT completadas en el período (sin IVA). */
export interface ProductivityReport {
  period: Period
  mechanics: {
    mechanic_id: number
    employee_code: string
    full_name: string
    work_orders_as_responsible: number
    jobs_completed: number
    labor_sale_attributed: string
    commission_total: string
    hours_logged: string
    labor_cost: string
  }[]
}

/** Valor del stock y bajo mínimo a hoy; consumo y movimientos del período. */
export interface InventoryReport {
  period: Period
  stock_value: string
  below_minimum: {
    part_id: number
    part_code: string
    name: string
    minimum_stock: string
    quantity_on_hand: string
    quantity_available: string
  }[]
  top_consumed: { part_id: number; part_code: string | null; name: string | null; quantity: string; cost: string }[]
  movements_by_type: { type: string; movements_count: number; quantity: string; total_cost: string }[]
}

/** Facturación por cliente y nuevos (período, con IVA); saldos por cobrar a hoy; vehículos con más visitas. */
export interface ClientsReport {
  period: Period
  new_clients: number
  top_clients: { client_id: number; full_name: string | null; invoices_count: number; total: string }[]
  receivables: {
    total: string
    clients: {
      client_id: number
      full_name: string | null
      phone: string | null
      invoices_count: number
      balance: string
      oldest_due_date: string | null
      /** Aseguradora o cliente (M11). */
      recipient_type?: RecipientType
      recipient_label?: string
    }[]
  }
  top_vehicles: { vehicle_id: number; plate: string | null; visits: number }[]
}

/** `insurer`: el cliente de la factura es el de una aseguradora (también dada de baja); si no, `customer`. */
export type RecipientType = 'insurer' | 'customer'

/** Saldo, vencido y antigüedad por días de atraso (con IVA). */
export interface ReceivableTotals {
  invoices_count: number
  balance: string
  overdue: string
  not_overdue: string
  days_1_30: string
  days_31_60: string
  days_61_90: string
  days_over_90: string
}

/** Cuentas por cobrar a hoy (M11): facturas emitidas con saldo; vence en `due_date` o, al contado, en la emisión. */
export interface ReceivablesReport {
  as_of: string
  totals: ReceivableTotals
  by_recipient: (ReceivableTotals & { recipient_type: RecipientType; recipient_label: string })[]
  clients: {
    client_id: number
    full_name: string | null
    document_number: string | null
    recipient_type: RecipientType
    recipient_label: string
    invoices_count: number
    balance: string
    overdue: string
    oldest_due_date: string
    max_days_overdue: number
  }[]
  /** Solo con `client_id`. */
  invoices?: {
    invoice_id: number
    number: string | null
    issue_date: string
    condition: string
    due_date: string
    days_overdue: number
    work_order_code: string | null
    claim_code: string | null
    total: string
    paid_total: string
    credited_total: string
    /** Retenciones vigentes (M12). */
    withheld_total?: string
    balance: string
  }[]
}

/** Fila del reporte de siniestros: sin IVA hasta el reparto; facturado, cobrado y saldo con IVA. */
export interface ClaimsReportRow {
  claim_id: number
  code: string
  claim_number: string | null
  insurer_name: string | null
  status: string
  loss_date: string
  plate: string | null
  deductible_amount: string | null
  budgeted_insurer: string
  authorized_total: string
  accepted_owner_amount: string
  allocated_insurer: string
  allocated_owner: string
  allocated_workshop: string
  invoiced_insurer: string
  collected_insurer: string
  balance_insurer: string
  invoiced_customer: string
  collected_customer: string
  balance_customer: string
  alerts_count: number
}

type ClaimsReportAmount = Exclude<
  keyof ClaimsReportRow,
  'claim_id' | 'code' | 'claim_number' | 'insurer_name' | 'status' | 'loss_date' | 'plate' | 'deductible_amount' | 'alerts_count'
>

/** Siniestros con la fecha del siniestro en el período (M11). */
export interface ClaimsReport {
  period: Period
  totals: { claims_count: number } & Record<ClaimsReportAmount, string>
  claims: ClaimsReportRow[]
}

/** Métricas de una aseguradora o del total en el reporte de aseguradoras (ASE-03). Importes como string (BCMath). */
export interface InsurersReportMetrics {
  claims_count: number
  open_claims_count: number
  closed_claims_count: number
  cancelled_claims_count: number
  /** Sin IVA. */
  budgeted_insurer: string
  authorized_total: string
  /** `null` si no hubo nada presupuestado a la aseguradora. */
  authorized_percentage: string | null
  authorization_difference: string
  /** Con IVA. */
  invoiced_insurer: string
  collected_insurer: string
  balance_insurer: string
  authorization_measured_count: number
  authorization_without_data_count: number
  /** `null` = "sin dato", nunca cero. */
  authorization_average_days: string | null
  authorization_min_days: number | null
  authorization_max_days: number | null
  collection_measured_count: number
  collection_average_days: string | null
  unsettled_invoices_count: number
  unsettled_max_days_overdue: number | null
}

export interface InsurersReportInsurer {
  insurer_id: number
  insurer_code: string
  insurer_name: string | null
  /** "Activa", "Inactiva" o "Eliminada". */
  insurer_status: string
  /** `null`: el predeterminado. */
  payment_term_days: number | null
}

export interface InsurersReportReason {
  reason: string | null
  reason_label: string
  lines_count: number
  budgeted_total: string
}

export interface InsurersReportAging {
  invoices_count: number
  balance: string
  overdue: string
  not_overdue: string
  days_1_30: string
  days_31_60: string
  days_61_90: string
  days_over_90: string
}

export interface InsurersReportEconomics {
  work_orders_count: number
  sale_total: string
  cost_total: string
  gross_margin: string
  margin_percentage: string | null
  without_closing_count: number
  incomplete_cost_count: number
}

/** Aseguradoras con siniestros en el período (por fecha del siniestro), ASE-03. */
export interface InsurersReport {
  period: Period
  totals: { insurers_count: number } & InsurersReportMetrics
  insurers: (InsurersReportInsurer & InsurersReportMetrics)[]
  rejection_reasons: InsurersReportReason[]
  rejection_reasons_by_insurer: ({ insurer_id: number; insurer_name: string | null } & InsurersReportReason)[]
  /** A hoy, sin período: lo de `reports/receivables` con `recipient_type=insurer`. */
  receivables_as_of_today: {
    as_of: string
    totals: InsurersReportAging
    insurers: (InsurersReportInsurer & InsurersReportAging & { max_days_overdue: number })[]
  }
  /** Solo con `work-orders.view-economics`. */
  profitability?: {
    totals: InsurersReportEconomics
    insurers: ({ insurer_id: number; insurer_name: string | null } & InsurersReportEconomics)[]
  }
}

/** Documentos sin copia de los datos del emisor (FAC-01). Sin período: lista todos. */
export interface IssuerSnapshotsReport {
  totals: { invoices_count: number; credit_notes_count: number }
  invoices: { invoice_id: number; number: string; issue_date: string; customer_name: string; status: string; total: string }[]
  credit_notes: {
    credit_note_id: number
    number: string
    stamp_number: string | null
    issue_date: string
    invoice_number: string | null
    status: string
    total: string
  }[]
}

/** Medios que se acreditan (el efectivo va a la caja). */
export type SettlementMethod = 'transfer' | 'check' | 'card'

/** Tipo de entrada de dinero de una cuenta (CON-04): acreditación suelta, liquidación de tarjeta o lote. */
export type SettlementMovementType = 'payment_settlement' | 'card_settlement' | 'payment_batch_settlement'

/** Vista del reporte de acreditaciones (CON-05): pendientes a hoy, comisiones y gastos, o diferencias. */
export type SettlementView = 'pending' | 'fees' | 'differences'

interface CountAndAmount {
  count: number
  amount: string
}

/** Pendientes a hoy (CON-05, reporte 1): sin acreditar, en aprobación, rechazados, sin conciliar y partidas sin registro. */
export interface SettlementsPendingReport {
  as_of: string
  totals: {
    unsettled_count: number
    unsettled_amount: string
    awaiting_approval_count: number
    awaiting_approval_amount: string
    rejected_count: number
    rejected_amount: string
    unreconciled_count: number
    unreconciled_amount: string
    unregistered_count: number
    unregistered_amount: string
  }
  unsettled_by_age: (CountAndAmount & { age: string; age_label: string })[]
  unsettled_by_method: (CountAndAmount & { method: SettlementMethod; method_label: string })[]
  /** Un cobro suelto o un lote entero (por el importe de la transferencia). */
  unsettled: {
    type: 'payment' | 'payment_batch'
    type_label: string
    id: number
    method: SettlementMethod
    method_label: string
    code: string | null
    reference: string | null
    payer: string | null
    invoice_id: number | null
    invoice_number: string | null
    invoices_count: number
    date: string
    amount: string
    pending_days: number
  }[]
  awaiting_approval: {
    type: SettlementMovementType
    type_label: string
    id: number
    code: string | null
    payer: string | null
    bank_account_name: string | null
    credited_on: string | null
    credited_amount: string
    difference_amount: string
    requested_at: string | null
    requested_by: string | null
  }[]
  /** Rechazados con el cobro o el lote todavía registrado: el administrador lo anula. */
  rejected: {
    type: 'payment' | 'payment_batch'
    type_label: string
    id: number
    payment_id: number | null
    payment_batch_id: number | null
    code: string | null
    payer: string | null
    bank_account_name: string | null
    amount: string
    rejected_on: string
    rejected_by: string | null
    rejection_reason: string | null
    days_since_rejection: number
  }[]
  unreconciled_by_account: (CountAndAmount & {
    bank_account_id: number
    bank_account_name: string
    oldest_credited_on: string
    last_reconciled_until: string | null
  })[]
  unreconciled: {
    type: SettlementMovementType
    type_label: string
    id: number
    code: string | null
    reference: string | null
    payer: string | null
    payment_batch_id: number | null
    bank_account_id: number
    bank_account_name: string
    credited_on: string
    amount: string
    days_unreconciled: number
  }[]
  unregistered_lines: {
    id: number
    bank_reconciliation_id: number
    bank_account_name: string | null
    reconciliation_period: string
    reconciliation_status: 'open' | 'closed'
    reconciliation_status_label: string
    statement_date: string
    description: string
    amount: string
  }[]
}

interface CardSettlementAmounts {
  gross_amount: string
  commission_amount: string
  commission_vat_amount: string
  vat_withholding_amount: string
  income_withholding_amount: string
  expected_net_amount: string
  credited_amount: string
  difference_amount: string
}

/** Comisiones, retenciones y gastos del período (CON-05, reporte 2). Las liquidaciones, por la fecha del documento. */
export interface SettlementsFeesReport {
  period: Period
  totals: {
    card_settlements_count: number
    gross_amount: string
    commission_amount: string
    commission_vat_amount: string
    vat_withholding_amount: string
    income_withholding_amount: string
    bank_charges_count: number
    bank_charges: string
  }
  by_processor: (CardSettlementAmounts & { processor_name: string; card_settlements_count: number })[]
  card_settlements: (CardSettlementAmounts & {
    card_settlement_id: number
    processor_name: string | null
    document_number: string
    stamp_number: string
    document_date: string
    credited_on: string
    bank_account_name: string | null
    payments_count: number
  })[]
  bank_charges_by_account: { bank_account_name: string; settlements_count: number; bank_charges: string }[]
  bank_charges_detail: {
    type: SettlementMovementType
    type_label: string
    id: number
    credited_on: string
    bank_account_name: string | null
    code: string | null
    payer: string | null
    bank_charges: string
  }[]
}

/** Diferencias del período por la fecha de acreditación (CON-05, reporte 3). Positiva: llegó de más. */
export interface SettlementsDifferencesReport {
  period: Period
  totals: {
    differences_count: number
    positive_count: number
    positive_amount: string
    negative_count: number
    negative_amount: string
    net_amount: string
  }
  by_type: { type: SettlementMovementType; type_label: string; differences_count: number; difference_amount: string }[]
  differences: {
    id: number
    credited_on: string
    type: SettlementMovementType
    type_label: string
    code: string | null
    reference: string | null
    payer: string | null
    bank_account_name: string | null
    expected_amount: string
    credited_amount: string
    bank_charges: string
    difference_amount: string
    difference_reason: string | null
    status: string
    status_label: string
    requested_by: string | null
    approved_by: string | null
  }[]
}

export type ReportKey =
  | 'sales'
  | 'budgets'
  | 'profitability'
  | 'productivity'
  | 'inventory'
  | 'clients'
  | 'receivables'
  | 'claims'
  | 'insurers'
  | 'issuer-snapshots'
  | 'settlements'

/** Reportes sin período: cuentas por cobrar es a hoy y los documentos sin copia del emisor, todos. */
export const UNDATED_REPORTS: ReportKey[] = ['receivables', 'issuer-snapshots']

/** ¿El reporte activo es sin período? Las acreditaciones dependen de la vista: los pendientes son a hoy (CON-05). */
export function isUndated(report: ReportKey, filters: Pick<ReportFilters, 'settlement_view'>): boolean {
  if (report === 'settlements') return filters.settlement_view === 'pending'
  return UNDATED_REPORTS.includes(report)
}

/** Ruta del reporte bajo `/reports`: las acreditaciones, una por vista. */
export function reportPath(report: ReportKey, filters: Pick<ReportFilters, 'settlement_view'>): string {
  return report === 'settlements' ? `settlements/${filters.settlement_view}` : report
}

/** Sin fechas, el backend toma el mes en curso. Cada reporte acepta solo sus filtros (`reportParams`). */
export interface ReportParams {
  date_from?: string
  date_to?: string
  group_by?: 'day' | 'month'
  recipient_type?: RecipientType
  client_id?: number
  insurer_id?: number
  status?: 'open' | 'closed' | 'cancelled'
  bank_account_id?: number
  card_processor_id?: number
  method?: SettlementMethod
  sign?: 'positive' | 'negative'
}

/** Estado de los filtros de la pantalla de reportes ('' = sin filtro). */
export interface ReportFilters {
  date_from: string
  date_to: string
  group_by: 'day' | 'month'
  recipient_type: RecipientType | ''
  client_id: number | null
  insurer_id: string
  status: '' | 'open' | 'closed' | 'cancelled'
  settlement_view: SettlementView
  bank_account_id: string
  card_processor_id: string
  method: SettlementMethod | ''
  sign: '' | 'positive' | 'negative'
}

/**
 * Parámetros del reporte activo, sin los filtros vacíos ni los de otros reportes: cuentas por cobrar es a hoy (sin
 * fechas) y filtra por destinatario y cliente; siniestros, por aseguradora y estado; aseguradoras, por aseguradora;
 * ventas agrupa por día o mes; las
 * acreditaciones, por cuenta y, según la vista, por medio (pendientes), procesadora (comisiones) o signo (diferencias).
 */
export function reportParams(report: ReportKey, filters: ReportFilters): ReportParams {
  const params: ReportParams = {}
  if (!isUndated(report, filters)) {
    if (filters.date_from) params.date_from = filters.date_from
    if (filters.date_to) params.date_to = filters.date_to
  }
  if (report === 'sales') params.group_by = filters.group_by
  if (report === 'receivables') {
    if (filters.recipient_type) params.recipient_type = filters.recipient_type
    if (filters.client_id !== null) params.client_id = filters.client_id
  }
  if (report === 'claims' || report === 'insurers') {
    if (filters.insurer_id) params.insurer_id = Number(filters.insurer_id)
    if (report === 'claims' && filters.status) params.status = filters.status
  }
  if (report === 'settlements') {
    if (filters.bank_account_id) params.bank_account_id = Number(filters.bank_account_id)
    if (filters.settlement_view === 'pending' && filters.method) params.method = filters.method
    if (filters.settlement_view === 'fees' && filters.card_processor_id) params.card_processor_id = Number(filters.card_processor_id)
    if (filters.settlement_view === 'differences' && filters.sign) params.sign = filters.sign
  }
  return params
}

export const reportsApi = {
  dashboard: () => getData<Dashboard>('/dashboard'),
  sales: (params: ReportParams) => getData<SalesReport>('/reports/sales', { ...params }),
  budgets: (params: ReportParams) => getData<BudgetsReport>('/reports/budgets', { ...params }),
  profitability: (params: ReportParams) => getData<ProfitabilityReport>('/reports/profitability', { ...params }),
  productivity: (params: ReportParams) => getData<ProductivityReport>('/reports/productivity', { ...params }),
  inventory: (params: ReportParams) => getData<InventoryReport>('/reports/inventory', { ...params }),
  clients: (params: ReportParams) => getData<ClientsReport>('/reports/clients', { ...params }),
  receivables: (params: ReportParams) => getData<ReceivablesReport>('/reports/receivables', { ...params }),
  claims: (params: ReportParams) => getData<ClaimsReport>('/reports/claims', { ...params }),
  insurers: (params: ReportParams) => getData<InsurersReport>('/reports/insurers', { ...params }),
  'issuer-snapshots': (params: ReportParams) => getData<IssuerSnapshotsReport>('/reports/issuer-snapshots', { ...params }),
  settlementsPending: (params: ReportParams) => getData<SettlementsPendingReport>('/reports/settlements/pending', { ...params }),
  settlementsFees: (params: ReportParams) => getData<SettlementsFeesReport>('/reports/settlements/fees', { ...params }),
  settlementsDifferences: (params: ReportParams) =>
    getData<SettlementsDifferencesReport>('/reports/settlements/differences', { ...params }),
  /** `path` sale de `reportPath`: la clave del reporte o `settlements/<vista>`. */
  download: (path: string, format: 'csv' | 'pdf', params: ReportParams) =>
    downloadFile(`/reports/${path}`, `reporte-${path.replace('/', '-')}.${format}`, { ...params, format }),
}
