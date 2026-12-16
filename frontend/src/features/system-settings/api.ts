import { deleteData, getData, patchWithMeta, postData } from '@/services/api'

/**
 * `GET /branding` (público): el logo del sistema tal como se subió (para fondos oscuros) y su versión negra (para
 * fondos claros), o `null` si no hay logo. Sin versión negra (JPG o PNG sin transparencia) las dos URL son iguales.
 */
export interface Branding {
  logo_url: string | null
  logo_black_url: string | null
  /** Ícono de la pestaña, independiente del logo; `null` usa el ícono original de la app. */
  favicon_url: string | null
}

export const BRANDING_KEY = ['branding'] as const
export const WORKSHOP_SETTINGS_KEY = ['system-settings', 'workshop'] as const

/** `GET /system-settings/workshop`: valores vigentes (lo guardado o, si no, el `.env`). */
export interface WorkshopSettings {
  company_name: string | null
  company_legal_name: string | null
  company_tax_id: string | null
  company_activity: string | null
  company_address: string | null
  company_city: string | null
  company_phone: string | null
  company_email: string | null
  default_tax_rate: number
  mail_from_name: string | null
  mail_from_address: string | null
  reminders_at: string
  invoice_due_soon_days: number
  invoice_overdue_repeat_days: number
  /** FAC-02: aviso interno del timbrado a tantos días del vencimiento y al llegar a ese porcentaje de uso. */
  invoice_stamp_alert_days: number
  invoice_stamp_alert_usage_percent: number
  /** COB-03 (D-07a): exigir una caja abierta para cobrar o pagar en efectivo. */
  cash_session_required: boolean
}

export type WorkshopSettingsValues = Record<keyof WorkshopSettings, string>

const NUMERIC_SETTINGS: (keyof WorkshopSettings)[] = [
  'default_tax_rate',
  'invoice_due_soon_days',
  'invoice_overdue_repeat_days',
  'invoice_stamp_alert_days',
  'invoice_stamp_alert_usage_percent',
]

/** Booleanos: en el formulario van como "true"/"false" y a la API como `true`/`false`. */
const BOOLEAN_SETTINGS: (keyof WorkshopSettings)[] = ['cash_session_required']

export function workshopSettingsValues(settings: WorkshopSettings): WorkshopSettingsValues {
  const entries = Object.entries(settings).map(([key, value]) => [key, value === null ? '' : String(value)])

  return Object.fromEntries(entries) as WorkshopSettingsValues
}

/**
 * Solo lo que cambió: guardar el resto fijaría en la base los valores del `.env`. Un campo vaciado va en `null`: la API
 * lo guarda vacío si es un dato de contacto del taller, lo rechaza si es el nombre, la razón social o el RUC, y si no
 * vuelve al valor por defecto (reglas 6.32). Los números van como número (0 es una tasa válida, no un vacío).
 */
export function changedWorkshopSettings(initial: WorkshopSettingsValues, values: WorkshopSettingsValues) {
  const changed = (Object.keys(values) as (keyof WorkshopSettings)[]).filter((key) => values[key] !== initial[key])

  return Object.fromEntries(
    changed.map((key) => {
      const value = values[key].trim()
      if (value === '') return [key, null]

      if (BOOLEAN_SETTINGS.includes(key)) return [key, value === 'true']

      return [key, NUMERIC_SETTINGS.includes(key) ? Number(value) : value]
    }),
  ) as Partial<Record<keyof WorkshopSettings, string | number | boolean | null>>
}

/** Formatos que dibuja bien el generador de PDF del backend (dompdf). */
export const LOGO_ACCEPT = 'image/png,image/jpeg'
export const LOGO_MAX_BYTES = 2 * 1024 * 1024

/** Favicon: solo PNG cuadrado (16 a 1024 px), hasta 512 KB. El backend valida y re-codifica (C1, historial 2.118). */
export const FAVICON_ACCEPT = '.png,image/png'
export const FAVICON_EXTENSIONS = ['png']
export const FAVICON_MAX_BYTES = 512 * 1024

export const systemSettingsApi = {
  branding: () => getData<Branding>('/branding'),
  workshop: () => getData<WorkshopSettings>('/system-settings/workshop'),
  /** `meta.warnings`: el efecto de cambiar la tasa de IVA. */
  updateWorkshop: (body: ReturnType<typeof changedWorkshopSettings>) =>
    patchWithMeta<WorkshopSettings, { warnings?: string[] }>('/system-settings/workshop', body),
  uploadLogo: (file: File) => {
    const form = new FormData()
    form.append('logo', file)
    return postData<Branding>('/system-settings/logo', form)
  },
  deleteLogo: () => deleteData<Branding>('/system-settings/logo'),
  uploadFavicon: (file: File) => {
    const form = new FormData()
    form.append('favicon', file)
    return postData<Branding>('/system-settings/favicon', form)
  },
  deleteFavicon: () => deleteData<Branding>('/system-settings/favicon'),
}
