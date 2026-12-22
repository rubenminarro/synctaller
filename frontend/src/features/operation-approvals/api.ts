import type { StatusMap } from '@/components/ui/StatusBadge'
import type { CancellationInput, CancellationReasonCodeValue } from '@/lib/cancellation'
import { getData, getPage, patchData, postData, postWithStatus } from '@/services/api'
import type { ListParams } from '@/types/api'

/**
 * Autorización adicional de operaciones sensibles (SEG-04, historial 2.156). Con la política `none` una anulación
 * responde como siempre; con `second_user` responde `202` con la solicitud, que aprueba otro usuario.
 */
export type SensitiveOperation =
  | 'invoice_cancel'
  | 'payment_cancel'
  | 'credit_note_cancel'
  | 'withholding_cancel'
  | 'cash_session_difference'
  | 'settlement_difference'
  | 'payment_batch_cancel'
  | 'client_refund'
  | 'client_credit_cancel'

export type ApprovalMode = 'none' | 'second_user'

export type OperationApprovalStatus = 'pending' | 'approved' | 'rejected' | 'withdrawn'

interface UserRef {
  id: number
  name: string
}

export interface OperationApproval {
  id: number
  operation: { value: SensitiveOperation; label: string }
  status: { value: OperationApprovalStatus; label: string }
  document: {
    id: number
    label: string
    invoice_id: number | null
    invoice_number: string | null
    customer_name: string | null
    /** CON-03: el lote de pago que se anula, o cuya acreditación tiene diferencia. */
    payment_batch_id?: number | null
    /** COB-07: el saldo a favor que se devuelve o se da de baja. */
    client_credit_id?: number | null
  }
  amount: string
  document_date: string | null
  reason: string
  reason_code: CancellationReasonCodeValue | null
  requested_by: UserRef | null
  requested_at: string
  decided_by: UserRef | null
  decided_at: string | null
  decision_notes: string | null
}

/** Clave `pending_approval` de factura, pago, nota de crédito y retención: la solicitud pendiente, o `null`. */
export interface PendingApproval {
  id: number
  requested_by: UserRef | null
  requested_at: string
}

export interface OperationPolicy {
  operation: { value: SensitiveOperation; label: string }
  /** Las operaciones de la Fase 2 todavía no existen y no se configuran. */
  available: boolean
  mode: { value: ApprovalMode; label: string }
  min_amount: string | null
  min_age_days: number | null
  /** Usuarios que pueden aprobarla (el administrador y quien tenga el permiso de aprobación). */
  approvers_count: number
  updated_at: string | null
  updated_by: UserRef | null
}

export interface OperationPolicyInput {
  mode: ApprovalMode
  min_amount: number | null
  min_age_days: number | null
}

export const APPROVAL_MODES: Record<ApprovalMode, string> = {
  none: 'Sin aprobación',
  second_user: 'Aprobación de otro usuario',
}

export const OPERATION_APPROVAL_STATUS: StatusMap = {
  pending: { label: 'Pendiente', color: 'yellow' },
  approved: { label: 'Aprobada', color: 'green' },
  rejected: { label: 'Rechazada', color: 'red' },
  withdrawn: { label: 'Retirada', color: 'secondary' },
}

export const SENSITIVE_OPERATIONS: Record<SensitiveOperation, string> = {
  invoice_cancel: 'Anular una factura',
  payment_cancel: 'Anular un pago',
  credit_note_cancel: 'Anular una nota de crédito',
  withholding_cancel: 'Anular una retención',
  cash_session_difference: 'Cerrar la caja con diferencia',
  settlement_difference: 'Acreditar un cobro con diferencia',
  payment_batch_cancel: 'Anular un lote de pago',
  client_refund: 'Devolver dinero',
  client_credit_cancel: 'Dar de baja un saldo a favor',
}

/** Resultado de `POST …/cancel`: el documento anulado o, con `202`, la solicitud pendiente. */
export type CancellationOutcome<T> = { pending: false; data: T } | { pending: true; approval: OperationApproval }

export async function postCancellation<T>(url: string, input: CancellationInput): Promise<CancellationOutcome<T>> {
  const { status, data } = await postWithStatus<T | OperationApproval>(url, input)
  return status === 202 ? { pending: true, approval: data as OperationApproval } : { pending: false, data: data as T }
}

/** El aviso de éxito de una anulación: hecha, o pendiente de aprobación. */
export function cancellationMessage(outcome: CancellationOutcome<unknown>, done: string): string {
  return outcome.pending ? 'La anulación quedó pendiente de aprobación: la debe aprobar otro usuario.' : done
}

export const operationApprovalsApi = {
  list: (params?: ListParams) => getPage<OperationApproval>('/operation-approvals', params),
  show: (id: number) => getData<OperationApproval>(`/operation-approvals/${id}`),
  approve: (id: number) => postData<OperationApproval>(`/operation-approvals/${id}/approve`),
  reject: (id: number, notes: string) => postData<OperationApproval>(`/operation-approvals/${id}/reject`, { notes }),
  withdraw: (id: number) => postData<OperationApproval>(`/operation-approvals/${id}/withdraw`),
}

export const operationPoliciesApi = {
  list: () => getData<OperationPolicy[]>('/operation-policies'),
  update: (operation: SensitiveOperation, input: OperationPolicyInput) =>
    patchData<OperationPolicy>(`/operation-policies/${operation}`, input),
}
