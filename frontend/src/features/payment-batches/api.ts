import type { ClientCreditBrief } from '@/features/client-credits/api'
import type { StatusMap } from '@/components/ui/StatusBadge'
import type { WithholdingTax } from '@/features/invoices/api'
import { postCancellation, type CancellationOutcome, type OperationApproval, type PendingApproval } from '@/features/operation-approvals/api'
import type { PaymentSettlementRef, PaymentSettlementStatus, SettlementConfirmInput } from '@/features/payment-settlements/api'
import type { PaymentStatus } from '@/features/payments/api'
import type { ReconciliationRef } from '@/features/reconciliation/api'
import type { CashSessionRef } from '@/features/cash-sessions/api'
import type { CancellationInput, CancellationReasonCodeValue } from '@/lib/cancellation'
import { getData, getPage, postData, postWithStatus } from '@/services/api'
import type { ListParams } from '@/types/api'

/**
 * Lotes de pago (CON-03, reglas 6.50): una transferencia o un cheque de un pagador que paga dos o más de sus facturas,
 * con sus retenciones. Cada línea es un cobro común; la transferencia se imputa entera a las facturas, se anula entera y
 * se acredita una vez, por el lote. La imputación por factura la calcula el backend (vista previa).
 */
export type PaymentBatchStatus = 'registered' | 'cancelled'

export type PaymentBatchMethod = 'transfer' | 'check'

export const PAYMENT_BATCH_STATUS: StatusMap = {
  registered: { label: 'Registrado', color: 'green' },
  cancelled: { label: 'Anulado', color: 'secondary' },
}

/** Consultas a refrescar tras registrar, anular o acreditar un lote. */
export const BATCH_INVALIDATE = [['payment-batches'], ['payment-settlements'], ['payments'], ['invoices'], ['operation-approvals']]

export const PAYMENT_BATCH_METHODS: Record<PaymentBatchMethod, string> = {
  transfer: 'Transferencia',
  check: 'Cheque',
}

/** Clave `payment_batch` del cobro y de la retención (`PaymentBatchResource::brief`). */
export interface PaymentBatchRef {
  id: number
  code: string | null
}

interface UserRef {
  id: number
  name: string
}

/** `PaymentBatchResource` (listado y bandeja de acreditaciones). Guaraníes. */
export interface PaymentBatch {
  id: number
  code: string
  status: { value: PaymentBatchStatus; label: string }
  client: { id: number; display_name: string; document_number: string } | null
  method: { value: PaymentBatchMethod; label: string }
  batch_date: string
  reference: string
  bank: string | null
  transfer_amount: string
  notes: string | null
  invoices_count: number
  /** COB-07: lo que sobró de la transferencia y quedó como saldo a favor del pagador. */
  credit_remainder_amount?: string
  /** La acreditación vigente, o `null`: pendiente de acreditar. */
  settlement: PaymentSettlementRef | null
  /** Días sin acreditar (solo registrado y sin acreditación vigente). */
  pending_days: number | null
  pending_approval: PendingApproval | null
  created_by: UserRef | null
  created_at: string
  cancelled_at: string | null
  cancelled_by: UserRef | null
  cancellation_reason: string | null
  cancellation_reason_code: CancellationReasonCodeValue | null
}

/** `PaymentBatchSettlementResource`: la acreditación del lote. La diferencia la calcula el backend. */
export interface PaymentBatchSettlement {
  id: number
  status: { value: PaymentSettlementStatus; label: string }
  payment_batch: { id: number; code?: string; transfer_amount?: string; client_name?: string | null }
  bank_account: { id: number; name: string; bank_name: string; account_number: string } | null
  credited_on: string | null
  credited_amount: string | null
  bank_charges: string
  /** Acreditado + gastos bancarios − importe de la transferencia. */
  difference_amount: string
  difference_reason: string | null
  rejection_reason: string | null
  notes: string | null
  /** Rechazada con el lote todavía registrado: el administrador tiene que anular el lote. */
  batch_needs_cancel: boolean
  pending_approval: PendingApproval | null
  /** CON-04: la conciliación vigente que la marcó, o `null`. Mientras esté conciliada no se anula. */
  reconciliation: ReconciliationRef | null
  created_by: UserRef | null
  created_at: string
  cancelled_at: string | null
  cancelled_by: UserRef | null
  cancellation_reason: string | null
  cancellation_reason_code: CancellationReasonCodeValue | null
}

/** `ShowPaymentBatchResource`: el lote con un cobro por factura, sus retenciones y la acreditación vigente. */
export interface PaymentBatchDetail extends PaymentBatch {
  payments: {
    id: number
    invoice_id: number
    invoice_number: string | null
    receipt_number: string | null
    payment_date: string
    amount: string
    status: { value: PaymentStatus; label: string }
    cash_session: CashSessionRef | null
    cancel_cash_session: CashSessionRef | null
  }[]
  withholdings: {
    id: number
    invoice_id: number
    invoice_number: string | null
    tax: { value: WithholdingTax; label: string }
    amount: string
    certificate_number: string
    certificate_stamp_number: string
    withholding_date: string
    status: { value: string; label: string }
  }[]
  settlement_detail: PaymentBatchSettlement | null
  /** COB-07: el saldo a favor del remanente, o `null`. */
  client_credit?: ClientCreditBrief | null
}

export interface PaymentBatchPaymentInput {
  invoice_id: number
  amount: number | null
}

export interface PaymentBatchWithholdingInput {
  invoice_id: number
  tax: WithholdingTax
  amount: number | null
  certificate_number: string
  certificate_stamp_number: string
  withholding_date: string
}

export interface PaymentBatchInput {
  client_id: number | null
  method: PaymentBatchMethod
  batch_date: string
  reference: string
  bank: string | null
  transfer_amount: number | null
  notes: string | null
  payments: PaymentBatchPaymentInput[]
  withholdings: PaymentBatchWithholdingInput[]
  /** COB-03: la caja, cuando el usuario tiene varias abiertas. */
  cash_session_id?: number | null
  /** COB-07: el sobrante de la transferencia queda como saldo a favor del pagador (con una factura o ninguna, P-6). */
  credit_remainder?: boolean
}

/** Respuesta de `POST payment-batches/preview` (regla 6): la imputación por factura, sin guardar. */
export interface PaymentBatchPreview {
  transfer_amount: string | null
  payments_total: string
  withholdings_total: string
  /** Transferencia − cobros: positivo, falta imputar; negativo, los cobros la superan. `null` sin transferencia. */
  difference_amount: string | null
  /** COB-07: lo que quedaría como saldo a favor (con la marca y sobrante), o `0.00`. */
  credit_remainder_amount: string
  invoices: {
    invoice_id: number
    number: string | null
    issue_date: string
    condition: string
    balance: string
    payment_amount: string
    withholding_amount: string
    balance_after: string
  }[]
}

/** Resultado de acreditar el lote: la acreditación o, con `202`, la solicitud de aprobación de la diferencia. */
export type BatchSettlementOutcome = { pending: false; data: PaymentBatchSettlement } | { pending: true; approval: OperationApproval }

export interface BatchCancellationInput extends CancellationInput {
  cash_session_id?: number | null
}

export const paymentBatchesApi = {
  list: (params: ListParams) => getPage<PaymentBatch>('/payment-batches', params),
  show: (id: number) => getData<PaymentBatchDetail>(`/payment-batches/${id}`),
  preview: (body: PaymentBatchInput) => postData<PaymentBatchPreview>('/payment-batches/preview', body),
  register: (body: PaymentBatchInput) => postData<PaymentBatchDetail>('/payment-batches', body),
  cancel: (id: number, input: BatchCancellationInput): Promise<CancellationOutcome<PaymentBatchDetail>> =>
    postCancellation<PaymentBatchDetail>(`/payment-batches/${id}/cancel`, input),
  confirmSettlement: async (id: number, body: SettlementConfirmInput): Promise<BatchSettlementOutcome> => {
    const { status, data } = await postWithStatus<PaymentBatchSettlement | OperationApproval>(`/payment-batches/${id}/settlement`, body)
    return status === 202 ? { pending: true, approval: data as OperationApproval } : { pending: false, data: data as PaymentBatchSettlement }
  },
  rejectSettlement: (id: number, reason: string) =>
    postData<PaymentBatchSettlement>(`/payment-batches/${id}/settlement/reject`, { reason }),
  cancelSettlement: (id: number, input: CancellationInput) =>
    postData<PaymentBatchSettlement>(`/payment-batch-settlements/${id}/cancel`, input),
}
