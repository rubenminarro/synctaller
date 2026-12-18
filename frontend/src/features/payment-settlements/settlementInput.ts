import type { SettlementConfirmInput } from '@/features/payment-settlements/api'
import { nullIfEmpty, toNumber } from '@/lib/forms'

export interface SettlementConfirmForm {
  bankAccountId: string
  creditedOn: string
  creditedAmount: string
  bankCharges: string
  differenceReason: string
  notes: string
}

/**
 * Cuerpo de `POST payments/{id}/settlement` (CON-02a). La diferencia no viaja: la calcula el backend. Gastos vacíos
 * cuentan como cero en el backend.
 */
export function settlementConfirmInput(form: SettlementConfirmForm): SettlementConfirmInput {
  return {
    bank_account_id: form.bankAccountId === '' ? null : Number(form.bankAccountId),
    credited_on: form.creditedOn,
    credited_amount: toNumber(form.creditedAmount),
    bank_charges: toNumber(form.bankCharges),
    difference_reason: nullIfEmpty(form.differenceReason),
    notes: nullIfEmpty(form.notes),
  }
}
