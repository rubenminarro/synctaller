import type { WithholdingTax } from '@/features/invoices/api'
import type { PaymentBatchInput, PaymentBatchMethod } from '@/features/payment-batches/api'
import { nullIfEmpty, toNumber } from '@/lib/forms'

export interface BatchWithholdingForm {
  /** Clave local de la fila (no viaja). */
  key: number
  invoiceId: string
  tax: WithholdingTax
  amount: string
  certificateNumber: string
  certificateStampNumber: string
  withholdingDate: string
}

export interface BatchForm {
  clientId: number | null
  method: PaymentBatchMethod
  batchDate: string
  reference: string
  bank: string
  transferAmount: string
  notes: string
  /** Importe del cobro por factura (id de la factura → texto del campo). Las vacías no van al lote. */
  amounts: Record<number, string>
  /** Orden de las facturas en la pantalla: el de los cobros del request, para leer los errores por línea. */
  invoiceOrder: number[]
  withholdings: BatchWithholdingForm[]
  /** COB-07: lo que sobre de la transferencia queda como saldo a favor del pagador. */
  creditRemainder?: boolean
}

/**
 * Cuerpo de `POST payment-batches` y de su vista previa (CON-03). Solo las facturas con cobro, en el orden de la
 * pantalla; las retenciones, en el orden en que se cargaron. Imputación, saldos y diferencia los calcula el backend.
 */
export function paymentBatchInput(form: BatchForm): PaymentBatchInput {
  return {
    client_id: form.clientId,
    method: form.method,
    batch_date: form.batchDate,
    reference: form.reference.trim(),
    bank: nullIfEmpty(form.bank),
    transfer_amount: toNumber(form.transferAmount),
    notes: nullIfEmpty(form.notes),
    payments: batchInvoiceIds(form).map((invoiceId) => ({ invoice_id: invoiceId, amount: toNumber(form.amounts[invoiceId] ?? '') })),
    withholdings: form.withholdings.map((withholding) => ({
      invoice_id: Number(withholding.invoiceId),
      tax: withholding.tax,
      amount: toNumber(withholding.amount),
      certificate_number: withholding.certificateNumber.trim(),
      certificate_stamp_number: withholding.certificateStampNumber.trim(),
      withholding_date: withholding.withholdingDate,
    })),
    ...(form.creditRemainder ? { credit_remainder: true } : {}),
  }
}

/** Las facturas con cobro cargado, en el orden de la pantalla: el índice es el de `payments.N` en los errores. */
export function batchInvoiceIds(form: Pick<BatchForm, 'amounts' | 'invoiceOrder'>): number[] {
  return form.invoiceOrder.filter((invoiceId) => (form.amounts[invoiceId] ?? '').trim() !== '')
}
