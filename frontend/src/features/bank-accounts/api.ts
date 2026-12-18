import { deleteData, getPage, patchData, postData } from '@/services/api'
import type { ListParams } from '@/types/api'

export type BankAccountType = 'checking' | 'savings'

/** Etiquetas de `BankAccountType` del backend. */
export const BANK_ACCOUNT_TYPE_LABELS: Record<BankAccountType, string> = {
  checking: 'Cuenta corriente',
  savings: 'Caja de ahorro',
}

/** `BankAccountResource` (CON-01): cuenta bancaria del taller, sin saldo ni movimientos. */
export interface BankAccount {
  id: number
  name: string
  bank_name: string
  account_type: BankAccountType
  account_number: string
  /** Sin titular, se entiende que es el taller. */
  holder_name: string | null
  is_active: boolean
  notes: string | null
  created_at: string
  updated_at: string
}

export interface BankAccountInput {
  name?: string
  bank_name?: string
  account_type?: BankAccountType
  account_number?: string
  holder_name?: string | null
  is_active?: boolean
  notes?: string | null
}

export const bankAccountsApi = {
  list: (params: ListParams) => getPage<BankAccount>('/bank-accounts', params),
  create: (body: BankAccountInput) => postData<BankAccount>('/bank-accounts', body),
  update: (id: number, body: BankAccountInput) => patchData<BankAccount>(`/bank-accounts/${id}`, body),
  remove: (id: number) => deleteData<null>(`/bank-accounts/${id}`),
}
