import type { StatusMap } from '@/components/ui/StatusBadge'
import type { CancellationInput, CancellationReasonCodeValue } from '@/lib/cancellation'
import { deleteData, downloadFile, getData, getPage, patchData, postData } from '@/services/api'
import type { ListParams } from '@/types/api'

/**
 * Conciliación manual contra el extracto (CON-04, reglas 6.51): por cuenta y período del extracto, se marcan los
 * movimientos del sistema que el extracto muestra (acreditaciones sueltas, liquidaciones de tarjeta y acreditaciones de
 * lote) y se anotan los créditos que el sistema no tiene. Los totales los calcula el backend; sin saldos.
 */
export type BankReconciliationStatus = 'open' | 'closed' | 'cancelled'

export type ReconciliationMovementType = 'payment_settlement' | 'card_settlement' | 'payment_batch_settlement'

export const BANK_RECONCILIATION_STATUS: StatusMap = {
  open: { label: 'Abierta', color: 'azure' },
  closed: { label: 'Cerrada', color: 'green' },
  cancelled: { label: 'Anulada', color: 'secondary' },
}

/** Consultas a refrescar tras cambiar una conciliación: las acreditaciones muestran si están conciliadas. */
export const RECONCILIATION_INVALIDATE = [['bank-reconciliations'], ['payment-settlements'], ['card-settlements'], ['payment-batches']]

export const RECONCILIATION_DOCUMENT_ACCEPT = '.pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp'
export const RECONCILIATION_DOCUMENT_MAX_BYTES = 10 * 1024 * 1024

interface UserRef {
  id: number
  name: string
}

/** Clave `reconciliation` de una acreditación, una liquidación o una acreditación de lote (`BankReconciliationResource::brief`). */
export interface ReconciliationRef {
  id: number
  status: { value: BankReconciliationStatus; label: string }
  period_start: string | null
  period_end: string | null
  bank_account_name: string | null
}

/** Totales de la regla 8: calculados si está abierta, los guardados al cerrar si no. Guaraníes. */
export interface ReconciliationTotals {
  reconciled_amount: string
  reconciled_count: number
  unreconciled_amount: string
  unreconciled_count: number
  unregistered_amount: string
  /** Conciliado + partidas sin registro: para comparar con los créditos del extracto. */
  statement_credits_total: string
}

/** `BankReconciliationResource` (historial). */
export interface BankReconciliation {
  id: number
  status: { value: BankReconciliationStatus; label: string }
  bank_account: { id: number; name: string; bank_name: string; account_number: string; is_active: boolean } | null
  period_start: string
  period_end: string
  statement_reference: string | null
  notes: string | null
  totals: ReconciliationTotals
  created_by: UserRef | null
  created_at: string
  closed_at: string | null
  closed_by: UserRef | null
  cancelled_at: string | null
  cancelled_by: UserRef | null
  cancellation_reason: string | null
  cancellation_reason_code: CancellationReasonCodeValue | null
}

/** Datos para mostrar de un movimiento del sistema. */
export interface MovementInfo {
  type: ReconciliationMovementType
  /** Transferencia, Cheque, Liquidación de tarjeta o Lote de pago. */
  type_label: string
  id: number
  /** Recibo, número de la factura-liquidación o código del lote. */
  code: string | null
  reference: string | null
  /** Cliente, procesadora o pagador del lote. */
  payer: string | null
  payment_batch_id: number | null
}

export interface ReconciliationItem {
  id: number
  movement: MovementInfo | null
  amount: string
  credited_on: string
  /** Fecha en el extracto si difiere de la acreditación (informativa). */
  statement_date: string | null
  /** De un período anterior (arrastre). */
  is_carried_over: boolean
}

export interface UnregisteredLine {
  id: number
  statement_date: string
  amount: string
  description: string
  created_by: UserRef | null
  created_at: string
}

export interface ReconciliationDocument {
  id: number
  bank_reconciliation_id: number
  original_name: string
  mime: string
  size: number
  notes: string | null
  uploaded_by: UserRef | null
  created_at: string
}

/** `ShowBankReconciliationResource`. */
export interface BankReconciliationDetail extends BankReconciliation {
  items: ReconciliationItem[]
  unregistered_lines: UnregisteredLine[]
  documents: ReconciliationDocument[]
}

/** Fila de `GET bank-reconciliations/{id}/movements`: un candidato, marcado aquí (`item`) o sin conciliar. */
export interface CandidateMovement extends MovementInfo {
  key: string
  credited_on: string
  amount: string
  is_carried_over: boolean
  item: { id: number; statement_date: string | null } | null
}

export interface ReconciliationInput {
  bank_account_id: number | null
  period_start: string
  period_end: string
  statement_reference: string | null
  notes: string | null
}

export interface MarkInput {
  type: ReconciliationMovementType
  id: number
  statement_date?: string | null
}

export interface UnregisteredLineInput {
  statement_date: string
  amount: number | null
  description: string
}

export const bankReconciliationsApi = {
  list: (params: ListParams) => getPage<BankReconciliation>('/bank-reconciliations', params),
  show: (id: number) => getData<BankReconciliationDetail>(`/bank-reconciliations/${id}`),
  movements: (id: number, params: ListParams) => getPage<CandidateMovement>(`/bank-reconciliations/${id}/movements`, params),
  create: (body: ReconciliationInput) => postData<BankReconciliationDetail>('/bank-reconciliations', body),
  update: (id: number, body: Partial<ReconciliationInput>) => patchData<BankReconciliationDetail>(`/bank-reconciliations/${id}`, body),
  mark: (id: number, movements: MarkInput[]) => postData<BankReconciliationDetail>(`/bank-reconciliations/${id}/items`, { movements }),
  unmark: (id: number, itemId: number) => deleteData<BankReconciliationDetail>(`/bank-reconciliations/${id}/items/${itemId}`),
  addLine: (id: number, body: UnregisteredLineInput) => postData<BankReconciliationDetail>(`/bank-reconciliations/${id}/unregistered-lines`, body),
  removeLine: (id: number, lineId: number) => deleteData<BankReconciliationDetail>(`/bank-reconciliations/${id}/unregistered-lines/${lineId}`),
  close: (id: number) => postData<BankReconciliationDetail>(`/bank-reconciliations/${id}/close`),
  cancel: (id: number, input: CancellationInput) => postData<BankReconciliationDetail>(`/bank-reconciliations/${id}/cancel`, input),
  uploadDocument: (id: number, file: File, notes: string) => {
    const form = new FormData()
    form.append('file', file)
    if (notes.trim()) form.append('notes', notes.trim())
    return postData<ReconciliationDocument>(`/bank-reconciliations/${id}/documents`, form)
  },
  downloadDocument: (id: number, document: Pick<ReconciliationDocument, 'id' | 'original_name'>) =>
    downloadFile(`/bank-reconciliations/${id}/documents/${document.id}`, document.original_name),
}
