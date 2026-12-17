// Formato para Paraguay: separador de miles ".", decimal ",". Los importes llegan como string (BCMath) o número.

type Numeric = string | number | null | undefined

const guaraniFormat = new Intl.NumberFormat('es-PY', { maximumFractionDigits: 0 })
const dateFormat = new Intl.DateTimeFormat('es-PY', { day: '2-digit', month: '2-digit', year: 'numeric' })
const dateTimeFormat = new Intl.DateTimeFormat('es-PY', {
  day: '2-digit',
  month: '2-digit',
  year: 'numeric',
  hour: '2-digit',
  minute: '2-digit',
})

function toNumber(value: Numeric): number | null {
  if (value === null || value === undefined || value === '') return null
  const number = typeof value === 'number' ? value : Number(value)
  return Number.isFinite(number) ? number : null
}

/** Guaraníes enteros: `Gs. 1.250.000`. */
export function formatGuarani(value: Numeric): string {
  const number = toNumber(value)
  return number === null ? '—' : `Gs. ${guaraniFormat.format(number)}`
}

/** Importes sin IVA (precios de catálogo, presupuestos): guaraníes con hasta 2 decimales, `Gs. 90.909,09`. */
export function formatMoney(value: Numeric): string {
  const number = toNumber(value)
  return number === null ? '—' : `Gs. ${new Intl.NumberFormat('es-PY', { maximumFractionDigits: 2 }).format(number)}`
}

/** Número con decimales fijos (importes sin IVA, porcentajes). */
export function formatDecimal(value: Numeric, digits = 2): string {
  const number = toNumber(value)
  if (number === null) return '—'
  return new Intl.NumberFormat('es-PY', { minimumFractionDigits: digits, maximumFractionDigits: digits }).format(number)
}

/** Porcentaje calculado por el backend (`"42.50"`): hasta 2 decimales, `42,5 %`. */
export function formatPercent(value: Numeric): string {
  const number = toNumber(value)
  return number === null ? '—' : `${new Intl.NumberFormat('es-PY', { maximumFractionDigits: 2 }).format(number)} %`
}

/** Cantidades de inventario: hasta 3 decimales, sin ceros de relleno. */
export function formatQuantity(value: Numeric): string {
  const number = toNumber(value)
  return number === null ? '—' : new Intl.NumberFormat('es-PY', { maximumFractionDigits: 3 }).format(number)
}

/** Fechas `YYYY-MM-DD` se leen como fecha local (sin desfase de zona horaria); el resto como ISO. */
function toDate(value: string | null | undefined): Date | null {
  if (!value) return null
  const dateOnly = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value)
  const date = dateOnly ? new Date(Number(dateOnly[1]), Number(dateOnly[2]) - 1, Number(dateOnly[3])) : new Date(value)
  return Number.isNaN(date.getTime()) ? null : date
}

/** Hoy en formato `YYYY-MM-DD` (fecha local), para topes de inputs `date`. */
export function todayInput(): string {
  const now = new Date()
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
}

/** Suma días a una fecha `YYYY-MM-DD` (fecha local) y la devuelve en el mismo formato; '' si la fecha no es válida. */
export function addDaysInput(value: string, days: number): string {
  const date = toDate(value)
  if (!date || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return ''
  date.setDate(date.getDate() + days)
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
}

export function formatDate(value: string | null | undefined): string {
  const date = toDate(value)
  return date ? dateFormat.format(date) : '—'
}

export function formatDateTime(value: string | null | undefined): string {
  const date = toDate(value)
  return date ? dateTimeFormat.format(date) : '—'
}

const relativeFormat = new Intl.RelativeTimeFormat('es', { numeric: 'auto' })

/** Tiempo transcurrido para avisos: `hace 5 minutos`, `ayer`; desde una semana, la fecha. */
export function formatRelative(value: string | null | undefined, now: Date = new Date()): string {
  const date = toDate(value)
  if (!date) return '—'

  const minutes = Math.round((date.getTime() - now.getTime()) / 60_000)
  if (Math.abs(minutes) < 1) return 'recién'
  if (Math.abs(minutes) < 60) return relativeFormat.format(minutes, 'minute')
  const hours = Math.round(minutes / 60)
  if (Math.abs(hours) < 24) return relativeFormat.format(hours, 'hour')
  const days = Math.round(hours / 24)
  return Math.abs(days) < 7 ? relativeFormat.format(days, 'day') : formatDate(value)
}

/** Período de un reporte: `Día 23/10/2026` o `Del 01/10/2026 al 31/10/2026`. */
export function formatPeriod(period: { date_from: string; date_to: string }): string {
  return period.date_from === period.date_to
    ? `Día ${formatDate(period.date_from)}`
    : `Del ${formatDate(period.date_from)} al ${formatDate(period.date_to)}`
}
