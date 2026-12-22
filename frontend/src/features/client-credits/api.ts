import type { StatusMap } from '@/components/ui/StatusBadge'
import type { CashSessionRef } from '@/features/cash-sessions/api'
import { postCancellation, type CancellationOutcome, type OperationApproval, type PendingApproval } from '@/features/operation-approvals/api'
import type { PaymentStatus } from '@/features/payments/api'
import type { CancellationInput, CancellationReasonCodeValue } from '@/lib/cancellation'
import { downloadFile, getData, getPage, postData, postWithStatus } from '@/services/api'
import type { ListParams } from '@/types/api'

/**
 * Saldos a favor del cliente (COB-07 y COB-09, reglas 6.53): nacen de una nota de crédito sobre lo cobrado o del
 * remanente de un lote de pago; se aplican a otra factura del mismo titular, se devuelven en dinero o se dan de baja.
 * El disponible, el estado y la antigüedad los calcula el backend.
 */
export type ClientCreditOrigin = 'credit_note' | 'payment_batch'

export type ClientCreditState = 'available' | 'used' | 'cancelled'

export type ClientRefundStatus = 'awaiting_approval' | 'registered' | 'rejected' | 'cancelled'

export type ClientRefundMethod = 'cash' | 'transfer' | 'check'

export const CLIENT_CREDIT_STATE: StatusMap = {
  available: { label: 'Disponible', color: 'green' },
  used: { label: 'Usado', color: 'secondary' },
  cancelled: { label: 'Anulado', color: 'red' },
}

export const CLIENT_CREDIT_ORIGINS: Record<ClientCreditOrigin, string> = {
  credit_note: 'Nota de crédito',
  payment_batch: 'Remanente de lote',
}

export const CLIENT_REFUND_STATUS: StatusMap = {
  awaiting_approval: { label: 'En aprobación', color: 'yellow' },
  registered: { label: 'Registrada', color: 'green' },
  rejected: { label: 'No aprobada', color: 'secondary' },
  cancelled: { label: 'Anulada', color: 'red' },
}

export const CLIENT_REFUND_METHODS: Record<ClientRefundMethod, string> = {
  cash: 'Efectivo',
  transfer: 'Transferencia',
  check: 'Cheque',
}

/** Consultas a refrescar tras aplicar, devolver, anular o dar de baja. */
export const CREDIT_INVALIDATE = [['client-credits'], ['invoices'], ['clients'], ['cash-sessions'], ['operation-approvals']]

interface UserRef {
  id: number
  name: string
}

/** Clave `client_credit` de la nota de crédito y del lote (`ClientCreditResource::brief`). */
export interface ClientCreditBrief {
  id: number
  code: string
  amount: string
  available: string
  state: { value: ClientCreditState; label: string }
}

/** `ClientCreditResource` (listado). Guaraníes. */
export interface ClientCredit {
  id: number
  code: string
  client: { id: number; display_name: string; document_number: string | null } | null
  origin: { value: ClientCreditOrigin; label: string }
  origin_document: {
    type: ClientCreditOrigin
    id: number
    number: string | null
    invoice_id: number | null
    invoice_number: string | null
  } | null
  credit_date: string
  amount: string
  applied_total: string
  refunded_total: string
  written_off_amount: string
  available: string
  state: { value: ClientCreditState; label: string }
  /** Días desde la fecha del saldo, solo con disponible. */
  age_days: number | null
  work_order_id: number | null
  written_off_at: string | null
  written_off_by: UserRef | null
  written_off_reason: string | null
  pending_approval: PendingApproval | null
  created_by: UserRef | null
  created_at: string
  cancelled_at: string | null
  cancelled_by: UserRef | null
  cancellation_reason: string | null
  cancellation_reason_code: CancellationReasonCodeValue | null
}

/** `ClientCreditApplicationResource`: una constancia de aplicación, no un cobro. */
export interface ClientCreditApplication {
  id: number
  code: string
  client_credit: { id: number; code: string | null }
  invoice_id: number
  invoice_number: string | null
  application_date: string
  amount: string
  notes: string | null
  status: { value: PaymentStatus; label: string }
  created_by: UserRef | null
  created_at: string
  cancelled_at: string | null
  cancelled_by: UserRef | null
  cancellation_reason: string | null
  cancellation_reason_code: CancellationReasonCodeValue | null
}

/** `ClientRefundResource`: quién la autorizó (`approved_by`, o quien la registró sin aprobación) y quién la ejecutó. */
export interface ClientRefund {
  id: number
  code: string
  client_credit: { id: number; code: string | null }
  refund_date: string
  amount: string
  method: { value: ClientRefundMethod; label: string }
  bank_account: { id: number; name: string; bank_name: string; account_number: string } | null
  reference: string | null
  reason: string
  status: { value: ClientRefundStatus; label: string }
  cash_session: CashSessionRef | null
  cancel_cash_session: CashSessionRef | null
  approved_by: UserRef | null
  rejection_reason: string | null
  pending_approval: PendingApproval | null
  created_by: UserRef | null
  created_at: string
  cancelled_at: string | null
  cancelled_by: UserRef | null
  cancellation_reason: string | null
  cancellation_reason_code: CancellationReasonCodeValue | null
}

/** `ShowClientCreditResource`. */
export interface ClientCreditDetail extends ClientCredit {
  applications: ClientCreditApplication[]
  refunds: ClientRefund[]
}

export interface ApplyCreditInput {
  invoice_id: number | null
  amount: number | null
  application_date: string
  notes: string | null
}

export interface RefundInput {
  amount: number | null
  method: ClientRefundMethod
  refund_date: string
  bank_account_id: number | null
  reference: string | null
  reason: string
  /** COB-03: la caja, cuando el usuario tiene varias abiertas. */
  cash_session_id?: number | null
}

export interface RefundCancellationInput extends CancellationInput {
  cash_session_id?: number | null
}

/** Resultado de devolver o dar de baja: hecho o, con `202`, la solicitud de aprobación. */
export type ApprovalOutcome<T> = { pending: false; data: T } | { pending: true; approval: OperationApproval }

async function postWithApproval<T>(url: string, body: unknown): Promise<ApprovalOutcome<T>> {
  const { status, data } = await postWithStatus<T | OperationApproval>(url, body)
  return status === 202 ? { pending: true, approval: data as OperationApproval } : { pending: false, data: data as T }
}

export const clientCreditsApi = {
  list: (params: ListParams) => getPage<ClientCredit>('/client-credits', params),
  show: (id: number) => getData<ClientCreditDetail>(`/client-credits/${id}`),
  apply: (id: number, body: ApplyCreditInput) => postData<ClientCreditApplication>(`/client-credits/${id}/applications`, body),
  refund: (id: number, body: RefundInput) => postWithApproval<ClientRefund>(`/client-credits/${id}/refunds`, body),
  writeOff: (id: number, reason: string) => postWithApproval<ClientCreditDetail>(`/client-credits/${id}/write-off`, { reason }),
  cancelApplication: (id: number, input: CancellationInput) =>
    postData<ClientCreditApplication>(`/client-credit-applications/${id}/cancel`, input),
  cancelRefund: (id: number, input: RefundCancellationInput): Promise<CancellationOutcome<ClientRefund>> =>
    postCancellation<ClientRefund>(`/client-refunds/${id}/cancel`, input),
  refundPdf: (refund: Pick<ClientRefund, 'id' | 'code'>) => downloadFile(`/client-refunds/${refund.id}/pdf`, `devolucion-${refund.code}.pdf`),
}

/** Cuerpo de la devolución: cuenta y referencia solo para transferencia o cheque. */
export function refundBody(input: RefundInput): RefundInput {
  const bank = input.method !== 'cash'
  return {
    ...input,
    bank_account_id: bank ? input.bank_account_id : null,
    reference: bank ? (input.reference?.trim() || null) : null,
    reason: input.reason.trim(),
  }
}
