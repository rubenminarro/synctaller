import type { StatusMap } from '@/components/ui/StatusBadge'
import type { OperationApproval, PendingApproval } from '@/features/operation-approvals/api'
import type { PaymentBatchRef } from '@/features/payment-batches/api'
import type { Payment, PaymentMethod, PaymentStatus } from '@/features/payments/api'
import type { ReconciliationRef } from '@/features/reconciliation/api'
import type { CancellationInput, CancellationReasonCodeValue } from '@/lib/cancellation'
import { deleteData, downloadFile, getData, getPage, postData, postWithStatus } from '@/services/api'
import type { ListParams } from '@/types/api'

/**
 * Acreditación de los cobros (CON-02a, reglas 6.49): si el dinero de un cobro por transferencia o cheque llegó a una
 * cuenta del taller. Nunca cambia el cobro ni el saldo de la factura. Un cobro sin acreditación vigente está pendiente.
 */
export type PaymentSettlementStatus = 'awaiting_approval' | 'confirmed' | 'rejected' | 'cancelled'

export const PAYMENT_SETTLEMENT_STATUS: StatusMap = {
  awaiting_approval: { label: 'En aprobación', color: 'yellow' },
  confirmed: { label: 'Acreditada', color: 'green' },
  rejected: { label: 'Rechazada', color: 'red' },
  cancelled: { label: 'Anulada', color: 'secondary' },
}

interface UserRef {
  id: number
  name: string
}

/** Clave `settlement` del cobro (`PaymentSettlementResource::brief`). */
export interface PaymentSettlementRef {
  id: number
  status: { value: PaymentSettlementStatus; label: string }
  credited_on: string | null
  bank_account_name: string | null
}

/** `PaymentSettlementResource`. Guaraníes; la diferencia la calcula el backend. */
export interface PaymentSettlement {
  id: number
  status: { value: PaymentSettlementStatus; label: string }
  payment: {
    id: number
    receipt_number: string | null
    payment_date: string
    amount: string
    method: { value: PaymentMethod; label: string }
    reference: string | null
    bank: string | null
    status: { value: PaymentStatus; label: string }
    invoice_id: number
    invoice_number: string | null
    customer_name: string | null
  }
  /** `null` si fue rechazada: el dinero no llegó. */
  bank_account: { id: number; name: string; bank_name: string; account_number: string } | null
  credited_on: string | null
  credited_amount: string | null
  bank_charges: string
  /** CON-02b: en una línea de liquidación de tarjeta, su comisión (IVA incluido) y sus retenciones; 0 en el resto. */
  commission_amount: string
  vat_withholding_amount: string
  income_withholding_amount: string
  /** La liquidación de tarjeta de la línea, o `null`. Una línea solo se anula con su liquidación. */
  card_settlement: { id: number; document_number: string; processor_name: string | null } | null
  /** CON-03: el lote del cobro, o `null`. Su fila se acredita y se anula con la acreditación del lote. */
  payment_batch: PaymentBatchRef | null
  /** Acreditado + gastos bancarios − importe del cobro. En una línea de liquidación, 0: la diferencia va en la cabecera. */
  difference_amount: string
  difference_reason: string | null
  rejection_reason: string | null
  notes: string | null
  /** Rechazada con el cobro todavía registrado: el administrador tiene que anular el cobro. */
  payment_needs_cancel: boolean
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

/** Cobro pendiente de acreditar (`PendingSettlementPaymentResource`). */
export interface PendingSettlementPayment extends Payment {
  pending_days: number
}

export interface SettlementConfirmInput {
  bank_account_id: number | null
  credited_on: string
  credited_amount: number | null
  bank_charges: number | null
  difference_reason: string | null
  notes: string | null
}

/** Resultado de confirmar: la acreditación o, con `202`, la solicitud de aprobación de la diferencia (SEG-04). */
export type SettlementConfirmOutcome = { pending: false; data: PaymentSettlement } | { pending: true; approval: OperationApproval }

export const paymentSettlementsApi = {
  pending: (params: ListParams) => getPage<PendingSettlementPayment>('/payment-settlements/pending', params),
  list: (params: ListParams) => getPage<PaymentSettlement>('/payment-settlements', params),
  show: (id: number) => getData<PaymentSettlement>(`/payment-settlements/${id}`),
  confirm: async (paymentId: number, body: SettlementConfirmInput): Promise<SettlementConfirmOutcome> => {
    const { status, data } = await postWithStatus<PaymentSettlement | OperationApproval>(`/payments/${paymentId}/settlement`, body)
    return status === 202 ? { pending: true, approval: data as OperationApproval } : { pending: false, data: data as PaymentSettlement }
  },
  reject: (paymentId: number, reason: string) =>
    postData<PaymentSettlement>(`/payments/${paymentId}/settlement/reject`, { reason }),
  cancel: (id: number, input: CancellationInput) => postData<PaymentSettlement>(`/payment-settlements/${id}/cancel`, input),
}

// ---------------------------------------------------------------------------------------------------------------------
// CON-02b: liquidaciones de tarjeta de las procesadoras
// ---------------------------------------------------------------------------------------------------------------------

export type CardSettlementStatus = 'awaiting_approval' | 'registered' | 'cancelled'

export const CARD_SETTLEMENT_STATUS: StatusMap = {
  awaiting_approval: { label: 'En aprobación', color: 'yellow' },
  registered: { label: 'Registrada', color: 'green' },
  cancelled: { label: 'Anulada', color: 'secondary' },
}

/** `CardSettlementDocumentResource`: la factura-liquidación adjunta. Se baja solo por la API. */
export interface CardSettlementDocument {
  id: number
  card_settlement_id: number
  original_name: string
  mime: string
  size: number
  sha256: string
  notes: string | null
  uploaded_by: UserRef | null
  created_at: string
}

/** `CardSettlementResource` (listado). Totales en guaraníes, calculados por el backend. */
export interface CardSettlement {
  id: number
  status: { value: CardSettlementStatus; label: string }
  processor: { id: number; name: string; tax_id: string | null } | null
  bank_account: { id: number; name: string; bank_name: string; account_number: string } | null
  document_number: string
  stamp_number: string
  document_date: string
  credited_on: string
  gross_amount: string
  /** Comisión con IVA incluido. */
  commission_amount: string
  commission_vat_amount: string
  vat_withholding_amount: string
  income_withholding_amount: string
  /** Bruto − comisión − retenciones. */
  expected_net_amount: string
  credited_amount: string
  /** Acreditado − neto esperado. */
  difference_amount: string
  difference_reason: string | null
  notes: string | null
  lines_count: number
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

/** Línea de `ShowCardSettlementResource`: un cobro con su comisión, sus retenciones y su neto. */
export interface CardSettlementLine {
  id: number
  status: { value: PaymentSettlementStatus; label: string }
  payment: {
    id: number
    receipt_number: string | null
    payment_date: string
    amount: string
    reference: string | null
    status: { value: PaymentStatus; label: string }
    invoice_id: number
    invoice_number: string | null
    customer_name: string | null
  }
  commission_amount: string
  vat_withholding_amount: string
  income_withholding_amount: string
  net_amount: string
}

export interface CardSettlementDetail extends CardSettlement {
  lines: CardSettlementLine[]
  documents: CardSettlementDocument[]
}

export interface CardSettlementLineInput {
  payment_id: number
  commission_amount: number | null
  vat_withholding_amount: number | null
  income_withholding_amount: number | null
}

export interface CardSettlementInput {
  card_processor_id: number | null
  bank_account_id: number | null
  document_number: string
  stamp_number: string
  document_date: string
  credited_on: string
  commission_vat_amount: number | null
  credited_amount: number | null
  difference_reason: string | null
  notes: string | null
  lines: CardSettlementLineInput[]
}

/** Respuesta de `POST card-settlements/preview` (P-7): los totales sin guardar. */
export interface CardSettlementPreview {
  gross_amount: string
  commission_amount: string
  commission_vat_amount: string
  vat_withholding_amount: string
  income_withholding_amount: string
  expected_net_amount: string
  credited_amount: string | null
  difference_amount: string | null
  lines: { payment_id: number; amount: string; net_amount: string }[]
}

/** Resultado de registrar: la liquidación o, con `202`, la solicitud de aprobación de la diferencia (SEG-04). */
export type CardSettlementOutcome = { pending: false; data: CardSettlementDetail } | { pending: true; approval: OperationApproval }

export const CARD_SETTLEMENT_DOCUMENT_ACCEPT = '.pdf,.xml,.jpg,.jpeg,.png,.webp,application/pdf,text/xml,application/xml,image/jpeg,image/png,image/webp'
export const CARD_SETTLEMENT_DOCUMENT_MAX_BYTES = 10 * 1024 * 1024

export const cardSettlementsApi = {
  list: (params: ListParams) => getPage<CardSettlement>('/card-settlements', params),
  show: (id: number) => getData<CardSettlementDetail>(`/card-settlements/${id}`),
  preview: (body: Partial<CardSettlementInput>) => postData<CardSettlementPreview>('/card-settlements/preview', body),
  register: async (body: CardSettlementInput): Promise<CardSettlementOutcome> => {
    const { status, data } = await postWithStatus<CardSettlementDetail | OperationApproval>('/card-settlements', body)
    return status === 202 ? { pending: true, approval: data as OperationApproval } : { pending: false, data: data as CardSettlementDetail }
  },
  cancel: (id: number, input: CancellationInput) => postData<CardSettlementDetail>(`/card-settlements/${id}/cancel`, input),
  uploadDocument: (id: number, file: File, notes: string) => {
    const form = new FormData()
    form.append('file', file)
    if (notes.trim()) form.append('notes', notes.trim())
    return postData<CardSettlementDocument>(`/card-settlements/${id}/documents`, form)
  },
  downloadDocument: (id: number, document: Pick<CardSettlementDocument, 'id' | 'original_name'>) =>
    downloadFile(`/card-settlements/${id}/documents/${document.id}/download`, document.original_name),
  removeDocument: (id: number, documentId: number, reason: string) =>
    deleteData(`/card-settlements/${id}/documents/${documentId}`, { reason }),
}
