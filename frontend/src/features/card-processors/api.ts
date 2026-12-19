import { deleteData, getPage, patchData, postData } from '@/services/api'
import type { ListParams } from '@/types/api'

/** `CardProcessorResource` (CON-02b): procesadora de tarjeta que liquida los cobros con tarjeta. */
export interface CardProcessor {
  id: number
  name: string
  /** RUC con dígito verificador, o `null`. */
  tax_id: string | null
  is_active: boolean
  notes: string | null
  created_at: string
  updated_at: string
}

export interface CardProcessorInput {
  name?: string
  tax_id?: string | null
  is_active?: boolean
  notes?: string | null
}

export const cardProcessorsApi = {
  list: (params: ListParams) => getPage<CardProcessor>('/card-processors', params),
  create: (body: CardProcessorInput) => postData<CardProcessor>('/card-processors', body),
  update: (id: number, body: CardProcessorInput) => patchData<CardProcessor>(`/card-processors/${id}`, body),
  remove: (id: number) => deleteData<null>(`/card-processors/${id}`),
}
