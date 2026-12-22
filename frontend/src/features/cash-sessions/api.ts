import type { StatusMap } from '@/components/ui/StatusBadge'
import type { CancellationInput, CancellationReasonCodeValue } from '@/lib/cancellation'
import type { OperationApproval, PendingApproval } from '@/features/operation-approvals/api'
import type { PaymentMethod } from '@/features/payments/api'
import { getData, getPage, getWithMeta, postData, postWithStatus } from '@/services/api'
import type { ListParams } from '@/types/api'

/**
 * Sesiones de caja, movimientos manuales y cierre con arqueo (COB-02 a COB-04, historial 2.171). El esperado, la
 * diferencia y los totales los calcula la API; operar exige el permiso y figurar entre los autorizados de la caja.
 */
export type CashSessionStatus = 'open' | 'closing' | 'closed'
export type CashMovementType = 'income' | 'expense' | 'withdrawal'

interface UserRef {
  id: number
  name: string
}

interface MethodTotals {
  method: PaymentMethod
  label: string
  count: number
  total: string
  cancelled_count: number
  cancelled_total: string
}

/** `summary` del detalle: el esperado (regla 16), su desglose, lo registrado por medio y los cheques (regla 18). */
export interface CashSessionSummary {
  expected_cash: string
  breakdown: {
    opening_amount: string
    payments: string
    payments_cancelled: string
    supplier_payments: string
    supplier_payments_cancelled: string
    /** COB-07: devoluciones de saldos a favor en efectivo y sus anulaciones. */
    client_refunds?: string
    client_refunds_cancelled?: string
    income: string
    expense: string
    withdrawal: string
  }
  payments_by_method: MethodTotals[]
  supplier_payments_by_method: MethodTotals[]
  /** COB-07: devoluciones de saldos a favor por medio. */
  client_refunds_by_method?: MethodTotals[]
  checks: {
    id: number
    amount: string
    bank: string | null
    reference: string | null
    invoice_number: string | null
    customer_name: string | null
    status: { value: 'registered' | 'cancelled'; label: string }
  }[]
}

/** `CashSessionResource`. `summary`, solo en el detalle, la apertura y el cierre. */
export interface CashSession {
  id: number
  cash_register?: { id: number; name: string }
  status: { value: CashSessionStatus; label: string }
  opening_amount: string
  opened_by?: UserRef | null
  opened_at: string
  expected_cash: string | null
  counted_cash: string | null
  difference: string | null
  difference_reason: string | null
  closed_by?: UserRef | null
  closed_at: string | null
  /** SEG-04: el cierre con diferencia pendiente de aprobación. */
  pending_approval?: PendingApproval | null
  summary?: CashSessionSummary
  created_at: string
  updated_at: string
}

/** La caja de un pago o pago a proveedor (`cash_session`, `cancel_cash_session`), o `null`: fuera de caja. */
export interface CashSessionRef {
  id: number
  cash_register_name: string | null
}

/** `CashMovementResource`. */
export interface CashMovement {
  id: number
  cash_session_id: number
  type: { value: CashMovementType; label: string }
  amount: string
  description: string
  status: { value: 'registered' | 'cancelled'; label: string }
  created_by?: UserRef | null
  created_at: string
  cancelled_at: string | null
  cancelled_by?: UserRef | null
  cancellation_reason: string | null
  cancellation_reason_code: CancellationReasonCodeValue | null
}

/** Anulación de un cobro o de un pago a proveedor: la caja de la contrapartida si la del pago ya cerró (regla 14). */
export interface CashCancellationInput extends CancellationInput {
  cash_session_id?: number | null
}

export interface OpenCashSessionInput {
  cash_register_id: number
  opening_amount: number | null
}

export interface CloseCashSessionInput {
  counted_cash: number | null
  difference_reason: string | null
}

export interface CashMovementInput {
  type: CashMovementType
  amount: number | null
  description: string
}

/** `GET cash-sessions/current`: las cajas abiertas que el usuario puede operar y si el taller exige una (D-07a). */
export interface CurrentCashSessions {
  sessions: CashSession[]
  sessionRequired: boolean
}

/** Resultado del cierre: la sesión cerrada o, con `202`, la solicitud de aprobación de la diferencia (SEG-04). */
export type CloseOutcome = { pending: false; data: CashSession } | { pending: true; approval: OperationApproval }

export const CASH_SESSION_STATUS: StatusMap = {
  open: { label: 'Abierta', color: 'green' },
  closing: { label: 'Cierre pendiente de aprobación', color: 'yellow' },
  closed: { label: 'Cerrada', color: 'secondary' },
}

export const CASH_MOVEMENT_TYPES: Record<CashMovementType, string> = {
  income: 'Ingreso',
  expense: 'Egreso',
  withdrawal: 'Retiro',
}

export const cashSessionsApi = {
  list: (params: ListParams) => getPage<CashSession>('/cash-sessions', params),
  current: async (): Promise<CurrentCashSessions> => {
    const { data, meta } = await getWithMeta<CashSession[], { session_required?: boolean } | null>('/cash-sessions/current')
    return { sessions: data, sessionRequired: Boolean(meta?.session_required) }
  },
  show: (id: number) => getData<CashSession>(`/cash-sessions/${id}`),
  open: (body: OpenCashSessionInput) => postData<CashSession>('/cash-sessions', body),
  close: async (id: number, body: CloseCashSessionInput): Promise<CloseOutcome> => {
    const { status, data } = await postWithStatus<CashSession | OperationApproval>(`/cash-sessions/${id}/close`, body)
    return status === 202 ? { pending: true, approval: data as OperationApproval } : { pending: false, data: data as CashSession }
  },
  movements: (id: number) => getData<CashMovement[]>(`/cash-sessions/${id}/movements`),
  createMovement: (id: number, body: CashMovementInput) => postData<CashMovement>(`/cash-sessions/${id}/movements`, body),
  cancelMovement: (id: number, input: CancellationInput) => postData<CashMovement>(`/cash-movements/${id}/cancel`, input),
}
