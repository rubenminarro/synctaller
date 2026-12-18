import type { BankAccountInput, BankAccountType } from '@/features/bank-accounts/api'
import { nullIfEmpty } from '@/lib/forms'

export interface BankAccountForm {
  name: string
  bankName: string
  accountType: BankAccountType
  accountNumber: string
  holderName: string
  isActive: boolean
  notes: string
}

/** Cuerpo del alta o la edición (CON-01): textos recortados y los opcionales vacíos en `null` (al editar, se vacían). */
export function bankAccountInput(form: BankAccountForm): BankAccountInput {
  return {
    name: form.name.trim(),
    bank_name: form.bankName.trim(),
    account_type: form.accountType,
    account_number: form.accountNumber.trim(),
    holder_name: nullIfEmpty(form.holderName),
    is_active: form.isActive,
    notes: nullIfEmpty(form.notes),
  }
}
