import type { StatusMap } from '@/components/ui/StatusBadge'
import type { OperationApproval, PendingApproval } from '@/features/operation-approvals/api'
import type { Payment, PaymentMethod, PaymentStatus } from '@/features/payments/api'
import type { CancellationInput, CancellationReasonCodeValue } from '@/lib/cancellation'
import { getData, getPage, postData, postWithStatus } from '@/services/api'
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
  /** Acreditado + gastos bancarios − importe del cobro. */
  difference_amount: string
  difference_reason: string | null
  rejection_reason: string | null
  notes: string | null
  /** Rechazada con el cobro todavía registrado: el administrador tiene que anular el cobro. */
  payment_needs_cancel: boolean
  pending_approval: PendingApproval | null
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
