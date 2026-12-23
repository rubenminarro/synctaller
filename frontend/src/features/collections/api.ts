import type { StatusMap } from '@/components/ui/StatusBadge'
import { todayInput } from '@/lib/format'
import { nullIfEmpty, toNumber } from '@/lib/forms'
import { getData, getPage, patchData, postData } from '@/services/api'
import type { ListParams } from '@/types/api'

/** Enums de la API (COB-06, reglas 8, 9, 11 y 13). */
export type CollectionChannel = 'phone' | 'whatsapp' | 'email' | 'in_person' | 'other'
export type CollectionResult = 'promise' | 'contacted' | 'no_answer' | 'dispute' | 'wrong_contact' | 'other'
export type PromiseStatus = 'pending' | 'kept' | 'broken'
export type FollowUpStatus = 'pending' | 'done'

export const COLLECTION_CHANNELS: Record<CollectionChannel, string> = {
  phone: 'Llamada',
  whatsapp: 'WhatsApp',
  email: 'Email',
  in_person: 'En persona',
  other: 'Otro',
}

export const COLLECTION_RESULTS: Record<CollectionResult, string> = {
  promise: 'Promesa de pago',
  contacted: 'Contactado, sin promesa',
  no_answer: 'No contesta',
  dispute: 'Reclama o no reconoce la deuda',
  wrong_contact: 'Dato de contacto erróneo',
  other: 'Otro',
}

export const PROMISE_STATUS: StatusMap = {
  pending: { label: 'Pendiente', color: 'yellow' },
  kept: { label: 'Cumplida', color: 'green' },
  broken: { label: 'Incumplida', color: 'red' },
}

export const FOLLOW_UP_STATUS: StatusMap = {
  pending: { label: 'Pendiente', color: 'blue' },
  done: { label: 'Hecho', color: 'secondary' },
}

interface UserRef {
  id: number
  name: string
}

export interface CollectionClaim {
  id: number
  code: string
  claim_number: string | null
  plate: string | null
}

/** Filtro de destinatario de la pantalla "Cobranza" (ASE-02): el mismo criterio que el reporte de cuentas por cobrar. */
export type CollectionRecipientType = 'customer' | 'insurer'

export const COLLECTION_RECIPIENT_TYPES: Record<CollectionRecipientType, string> = {
  customer: 'Clientes',
  insurer: 'Aseguradoras',
}

/** `CollectionActionResource`. El estado de la promesa y lo pagado en su plazo los calcula la API. */
export interface CollectionAction {
  id: number
  /** ASE-02: `insurer` es la aseguradora vigente del cliente, o null. */
  client: { id: number; display_name: string; document_number: string; phone: string; insurer?: { id: number; code: string } | null }
  /** ASE-02: el siniestro de la factura, si sale del reparto de uno. */
  invoice: { id: number; number: string | null; claim?: CollectionClaim | null } | null
  contacted_at: string
  channel: { value: CollectionChannel; label: string }
  result: { value: CollectionResult; label: string }
  contact_name: string | null
  notes: string | null
  promised_amount: string | null
  promised_date: string | null
  promise_paid: string | null
  promise_status: { value: PromiseStatus; label: string } | null
  next_contact_date: string | null
  assigned_to: UserRef | null
  follow_up_status: { value: FollowUpStatus; label: string } | null
  follow_up_done_at: string | null
  follow_up_done_by: UserRef | null
  created_by: UserRef | null
  created_at: string
  updated_at: string
}

export interface CollectionActionFormValues {
  invoice_id: string
  contacted_at: string
  channel: CollectionChannel
  result: CollectionResult
  contact_name: string
  notes: string
  promised_amount: string
  promised_date: string
  next_contact_date: string
  assigned_to: string
}

export const EMPTY_COLLECTION_ACTION: CollectionActionFormValues = {
  invoice_id: '',
  contacted_at: '',
  channel: 'phone',
  result: 'contacted',
  contact_name: '',
  notes: '',
  promised_amount: '',
  promised_date: '',
  next_contact_date: '',
  assigned_to: '',
}

export interface CollectionActionInput {
  client_id: number
  invoice_id?: number
  contacted_at?: string
  channel: CollectionChannel
  result: CollectionResult
  contact_name: string | null
  notes: string | null
  promised_amount?: number | null
  promised_date?: string
  next_contact_date?: string
  assigned_to?: number
}

/**
 * Cuerpo del alta (regla 10): el importe y la fecha prometidos solo van con una promesa; los opcionales vacíos no se
 * envían (sin fecha del contacto, la API toma ahora; sin responsable, quien registra).
 */
export function collectionActionInput(clientId: number, values: CollectionActionFormValues): CollectionActionInput {
  const body: CollectionActionInput = {
    client_id: clientId,
    channel: values.channel,
    result: values.result,
    contact_name: nullIfEmpty(values.contact_name),
    notes: nullIfEmpty(values.notes),
  }
  if (values.invoice_id) body.invoice_id = Number(values.invoice_id)
  // `datetime-local` (hora local, sin zona): la API la interpreta en la zona del taller.
  if (values.contacted_at) body.contacted_at = values.contacted_at.replace('T', ' ')
  if (values.result === 'promise') {
    body.promised_amount = toNumber(values.promised_amount)
    if (values.promised_date) body.promised_date = values.promised_date
  }
  if (values.next_contact_date) {
    body.next_contact_date = values.next_contact_date
    if (values.assigned_to) body.assigned_to = Number(values.assigned_to)
  }
  return body
}

/** Edición (regla 15): solo notas, contacto y seguimiento. */
export interface CollectionActionUpdate {
  contact_name?: string | null
  notes?: string | null
  next_contact_date?: string | null
  assigned_to?: number | null
  follow_up_done?: true
}

export const collectionsApi = {
  list: (params: ListParams) => getPage<CollectionAction>('/collection-actions', params),
  show: (id: number) => getData<CollectionAction>(`/collection-actions/${id}`),
  create: (body: CollectionActionInput) => postData<CollectionAction>('/collection-actions', body),
  update: (id: number, body: CollectionActionUpdate) => patchData<CollectionAction>(`/collection-actions/${id}`, body),
  /** Usuarios que pueden ser responsables del seguimiento (con `collection-actions.store`). */
  assignees: () => getData<UserRef[]>('/collection-actions/assignees'),
}

/** Parámetros de la agenda: seguimientos pendientes hasta hoy, del usuario o de todos (P-8). */
export function agendaParams(mine: boolean, userId: number | undefined, page: number): ListParams {
  return { follow_up_until: todayInput(), ...(mine && userId ? { assigned_to: userId } : {}), page, per_page: 10 }
}
