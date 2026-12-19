import type { CardSettlementInput } from '@/features/payment-settlements/api'
import { nullIfEmpty, toNumber } from '@/lib/forms'

export interface CardSettlementLineForm {
  paymentId: number
  commission: string
  vatWithholding: string
  incomeWithholding: string
}

export interface CardSettlementForm {
  processorId: string
  bankAccountId: string
  documentNumber: string
  stampNumber: string
  documentDate: string
  creditedOn: string
  commissionVat: string
  creditedAmount: string
  differenceReason: string
  notes: string
  lines: CardSettlementLineForm[]
}

/**
 * Cuerpo de `POST card-settlements` y de su vista previa (CON-02b). Los totales, el neto esperado y la diferencia no
 * viajan: los calcula el backend. La comisión vacía se manda en `null` (el backend la exige; 0 si no hay); las
 * retenciones vacías cuentan como cero.
 */
export function cardSettlementInput(form: CardSettlementForm): CardSettlementInput {
  return {
    card_processor_id: form.processorId === '' ? null : Number(form.processorId),
    bank_account_id: form.bankAccountId === '' ? null : Number(form.bankAccountId),
    document_number: form.documentNumber.trim(),
    stamp_number: form.stampNumber.trim(),
    document_date: form.documentDate,
    credited_on: form.creditedOn,
    commission_vat_amount: toNumber(form.commissionVat),
    credited_amount: toNumber(form.creditedAmount),
    difference_reason: nullIfEmpty(form.differenceReason),
    notes: nullIfEmpty(form.notes),
    lines: form.lines.map((line) => ({
      payment_id: line.paymentId,
      commission_amount: toNumber(line.commission),
      vat_withholding_amount: toNumber(line.vatWithholding),
      income_withholding_amount: toNumber(line.incomeWithholding),
    })),
  }
}

/** Solo lo que la vista previa necesita para calcular: las líneas, el IVA de la comisión y lo acreditado. */
export function cardSettlementPreviewInput(form: CardSettlementForm): Pick<CardSettlementInput, 'lines' | 'commission_vat_amount' | 'credited_amount'> {
  const { lines, commission_vat_amount, credited_amount } = cardSettlementInput(form)
  return { lines, commission_vat_amount, credited_amount }
}
