import { getData, patchData, postData } from '@/services/api'

/** `InvoiceStampResource`. */
export interface InvoiceStamp {
  id: number
  stamp_number: string
  establishment: string
  expedition_point: string
  /** FAC-08: datos vigentes del establecimiento registrado con ese código; `null` en la casa matriz. */
  establishment_detail: { id: number; name: string | null; address: string; city: string | null } | null
  valid_from: string
  valid_until: string
  next_number: number
  /** Próximo número de factura con formato (`001-001-0000001`). */
  next_invoice_number: string
  /** FAC-02: primer número del rango (el próximo número del alta). */
  first_number: number
  /** Número final autorizado; `null` si no se cargó. */
  last_number: number | null
  /** `null` si todavía no emitió ninguna factura. */
  last_used_number: number | null
  /** `null` sin número final. */
  available_numbers: number | null
  /** Porcentaje usado del rango, con un decimal; `null` sin número final. */
  usage_percent: number | null
  /** Días al fin de vigencia: 0 el último día, negativo si venció. */
  days_to_expiry: number
  /** Umbrales del taller cruzados (los calcula el backend). */
  alerts: { expiry: boolean; usage: boolean }
  is_active: boolean
  is_valid_today: boolean
  created_at: string
  updated_at: string
}

export interface InvoiceStampInput {
  stamp_number: string
  establishment: string
  expedition_point: string
  valid_from: string
  valid_until: string
  /** Vacío: empieza en 1. */
  next_number: number | null
  /** Número final autorizado; vacío si no se conoce. */
  last_number: number | null
  is_active: boolean
}

export interface InvoiceStampUpdate {
  valid_until: string
  last_number: number | null
  is_active: boolean
}

/** Texto de los días al vencimiento. */
export function expiryText(days: number): string {
  if (days < 0) return `Venció hace ${-days} día${days === -1 ? '' : 's'}`
  if (days === 0) return 'Vence hoy'
  return `Vence en ${days} día${days === 1 ? '' : 's'}`
}

/** Timbrados con los que se puede emitir hoy. */
export function issuableStamps(stamps: InvoiceStamp[]): InvoiceStamp[] {
  return stamps.filter((stamp) => stamp.is_active && stamp.is_valid_today)
}

export const invoiceStampsApi = {
  /** Sin paginar: activos primero. */
  list: () => getData<InvoiceStamp[]>('/invoice-stamps'),
  create: (body: InvoiceStampInput) => postData<InvoiceStamp>('/invoice-stamps', body),
  update: (id: number, body: InvoiceStampUpdate) => patchData<InvoiceStamp>(`/invoice-stamps/${id}`, body),
}

/** `EstablishmentResource` (FAC-08): establecimiento con dirección propia. La casa matriz no se registra. */
export interface Establishment {
  id: number
  /** 3 dígitos; no cambia después del alta. */
  code: string
  name: string | null
  address: string
  city: string | null
  created_at: string
  updated_at: string
}

export interface EstablishmentInput {
  code: string
  name: string | null
  address: string
  city: string | null
}

export type EstablishmentUpdate = Omit<EstablishmentInput, 'code'>

export const establishmentsApi = {
  /** Sin paginar, por código. Con los permisos de los timbrados. */
  list: () => getData<Establishment[]>('/establishments'),
  create: (body: EstablishmentInput) => postData<Establishment>('/establishments', body),
  update: (id: number, body: EstablishmentUpdate) => patchData<Establishment>(`/establishments/${id}`, body),
}
