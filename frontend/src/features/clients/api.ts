import type { Vehicle } from '@/features/vehicles/api'
import { nullIfEmpty } from '@/lib/forms'
import { deleteData, downloadFile, getData, getPage, patchData, postData } from '@/services/api'
import type { ListParams } from '@/types/api'

/** `ClientKind` del backend: persona o empresa (M1). */
export type ClientKind = 'person' | 'company'

export const CLIENT_KIND_LABELS: Record<ClientKind, string> = {
  person: 'Persona',
  company: 'Empresa',
}

/**
 * `ClientResource` (listado). Una persona trae nombre y apellido (`business_name` en null); una empresa, la razón
 * social (`first_name` y `last_name` en null). Para mostrarlo, siempre `display_name`.
 */
export interface ClientSummary {
  id: number
  kind: { value: ClientKind; label: string }
  document_number: string
  first_name: string | null
  last_name: string | null
  business_name: string | null
  display_name: string
  phone: string
  email: string
  address: string | null
  notifications_enabled: boolean
  notes: string | null
}

/** `ShowClientResource`: con vehículos (marca y modelo cargados). */
export interface Client extends ClientSummary {
  /** M11: su aseguradora vigente. Con ella la casilla de avisos no aplica: recibe solo los avisos de cobro de la aseguradora. */
  insurer?: { id: number; code: string } | null
  created_at: string
  updated_at: string
  vehicles: Vehicle[]
}

/** Valores del formulario de cliente (texto tal cual se escribe). */
export interface ClientFormValues {
  kind: ClientKind
  document_number: string
  first_name: string
  last_name: string
  business_name: string
  email: string
  phone: string
  address: string
  notifications_enabled: boolean
  notes: string
}

/** Cuerpo del alta y la edición: solo los campos del tipo elegido (el backend prohíbe los del otro). */
export type ClientInput = {
  kind: ClientKind
  document_number: string
  email: string
  phone: string
  /** null la vacía. */
  address: string | null
  notifications_enabled: boolean
  /** null las vacía. */
  notes: string | null
} & ({ first_name: string; last_name: string } | { business_name: string })

/**
 * Arma el cuerpo del formulario. Los obligatorios van siempre (vacíos, el backend responde 422 en el campo); los del
 * otro tipo no se envían (al editar, el backend rechaza nombre y apellido en null); el email va en minúsculas, como
 * lo exige el backend.
 */
export function clientInput(values: ClientFormValues): ClientInput {
  const common = {
    kind: values.kind,
    document_number: values.document_number.trim(),
    email: values.email.trim().toLowerCase(),
    phone: values.phone.trim(),
    address: nullIfEmpty(values.address),
    notifications_enabled: values.notifications_enabled,
    notes: nullIfEmpty(values.notes),
  }

  return values.kind === 'company'
    ? { ...common, business_name: values.business_name.trim() }
    : { ...common, first_name: values.first_name.trim(), last_name: values.last_name.trim() }
}

/** Movimiento del estado de cuenta (`FinancialLedgerQuery`, FAC-07). Montos con IVA, como string decimal. */
export interface StatementMovement {
  date: string
  type: string
  document_id: number
  document_number: string | null
  invoice_id: number
  invoice_number: string | null
  description: string
  debit: string
  credit: string
  balance: string
}

/** Factura con saldo a hoy (el mismo cálculo que el reporte de cuentas por cobrar). */
export interface StatementPendingInvoice {
  invoice_id: number
  number: string | null
  issue_date: string
  condition: string
  due_date: string
  days_overdue: number
  work_order_code: string | null
  claim_code: string | null
  /** ASE-02: el número de siniestro de la aseguradora. */
  claim_number?: string | null
  total: string
  paid_total: string
  credited_total: string
  withheld_total: string
  balance: string
}

/**
 * Estado de cuenta del cliente (COB-05, `GET clients/{id}/statement`). Los movimientos y su saldo son del período
 * (`from`–`to`, con el saldo anterior); `summary` y `pending_invoices` son a hoy (`as_of`).
 */
export interface ClientStatement {
  client: { id: number; display_name: string; document_number: string; address: string | null; phone: string; email: string }
  from: string | null
  to: string | null
  as_of: string
  summary: {
    balance: string
    overdue: string
    pending_invoices_count: number
    oldest_due_date: string | null
    max_days_overdue: number
    /** COB-07: lo disponible de sus saldos a favor (lo que el taller le debe). No se resta del saldo. */
    credit_available?: string
  }
  opening_balance: string
  movements: StatementMovement[]
  total_debit: string
  total_credit: string
  closing_balance: string
  pending_invoices: StatementPendingInvoice[]
}

export interface StatementPeriod {
  date_from: string
  date_to: string
}

/** `YYYY-MM-DD` de una fecha local (sin pasar por UTC: `toISOString()` a la noche da el día siguiente). */
function dateInput(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
}

/**
 * Período que propone la pantalla (COB-05, P-2): los últimos 3 meses hasta hoy. Si el día no existe en el mes de
 * inicio (31 de mayo → 31 de febrero), el último día de ese mes.
 */
export function defaultStatementPeriod(today: Date = new Date()): StatementPeriod {
  const day = today.getDate()
  const start = new Date(today.getFullYear(), today.getMonth() - 3, 1)
  const lastDay = new Date(start.getFullYear(), start.getMonth() + 1, 0).getDate()
  start.setDate(Math.min(day, lastDay))
  return { date_from: dateInput(start), date_to: dateInput(today) }
}

/** Parámetros del request: las fechas vacías no se envían (sin desde, toda la historia). */
export function statementParams(period: StatementPeriod): Partial<StatementPeriod> {
  const params: Partial<StatementPeriod> = {}
  if (period.date_from) params.date_from = period.date_from
  if (period.date_to) params.date_to = period.date_to
  return params
}

export const clientsApi = {
  list: (params: ListParams) => getPage<ClientSummary>('/clients', params),
  show: (id: number) => getData<Client>(`/clients/${id}`),
  create: (body: ClientInput) => postData<Client>('/clients', body),
  update: (id: number, body: ClientInput) => patchData<Client>(`/clients/${id}`, body),
  remove: (id: number) => deleteData(`/clients/${id}`),
  statement: (id: number, period: StatementPeriod) =>
    getData<ClientStatement>(`/clients/${id}/statement`, { ...statementParams(period) }),
  downloadStatement: (id: number, format: 'csv' | 'pdf', period: StatementPeriod) =>
    downloadFile(`/clients/${id}/statement`, `estado-de-cuenta-cliente-${id}.${format}`, {
      ...statementParams(period),
      format,
    }),
}
