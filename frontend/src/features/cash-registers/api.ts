import { deleteData, getData, patchData, postData } from '@/services/api'
import type { CashSessionStatus } from '@/features/cash-sessions/api'

/** Usuario autorizado a operar una caja (`CashRegisterResource.users`). */
export interface CashRegisterUser {
  id: number
  name: string
  full_name: string
}

/** `CashRegisterResource` (COB-01). */
export interface CashRegister {
  id: number
  name: string
  is_active: boolean
  users: CashRegisterUser[]
  /** COB-02: la sesión sin cerrar (abierta o con el cierre pendiente de aprobación), o `null`. */
  current_session: {
    id: number
    status: { value: CashSessionStatus; label: string }
    opened_at: string
    opened_by: { id: number; name: string } | null
  } | null
  created_at: string
  updated_at: string
}

/** Sin `user_ids` en la edición, los autorizados no cambian; con ellos, se reemplaza la lista entera. */
export interface CashRegisterInput {
  name?: string
  is_active?: boolean
  user_ids?: number[]
}

export const cashRegistersApi = {
  list: () => getData<CashRegister[]>('/cash-registers'),
  create: (body: CashRegisterInput) => postData<CashRegister>('/cash-registers', body),
  update: (id: number, body: CashRegisterInput) => patchData<CashRegister>(`/cash-registers/${id}`, body),
  remove: (id: number) => deleteData<null>(`/cash-registers/${id}`),
}
