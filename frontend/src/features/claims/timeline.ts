import { getData } from '@/services/api'

/** Categorías de la línea de tiempo (SIN-04, `App\Enums\ClaimTimelineCategory`). Cada una llega solo con su permiso. */
export type ClaimTimelineCategoryValue =
  | 'claim'
  | 'stage'
  | 'budget'
  | 'authorization'
  | 'document'
  | 'requirement'
  | 'work_order'
  | 'allocation'
  | 'invoice'
  | 'payment'

/** Color de Tabler por categoría (clases `bg-*`, que respetan el tema claro y oscuro). */
export const CLAIM_TIMELINE_COLOR: Record<ClaimTimelineCategoryValue, string> = {
  claim: 'bg-primary-lt',
  stage: 'bg-azure-lt',
  budget: 'bg-indigo-lt',
  authorization: 'bg-purple-lt',
  document: 'bg-secondary-lt',
  requirement: 'bg-teal-lt',
  work_order: 'bg-orange-lt',
  allocation: 'bg-yellow-lt',
  invoice: 'bg-green-lt',
  payment: 'bg-lime-lt',
}

/** Destino del enlace de un evento; llega en null si quien consulta no tiene el permiso del detalle. */
export interface ClaimTimelineLink {
  kind: 'budget' | 'work_order' | 'invoice' | 'delivery'
  id: number
}

export interface ClaimTimelineEvent {
  key: string
  category: { value: ClaimTimelineCategoryValue; label: string }
  type: string
  title: string
  description: string | null
  /** Motivo de una anulación, una baja o una cancelación («Duplicado · texto»). */
  reason: string | null
  occurred_on: string
  /** Null cuando el dato es solo una fecha (autorización, envío, pago, nota de crédito, retención). */
  occurred_at: string | null
  user_name: string | null
  /** Cierres por entrega o cancelación, sin un usuario que los haga. */
  automatic: boolean
  amount: string | null
  /** True con IVA, false sin IVA, null sin rótulo (retenciones y eventos sin importe). */
  amount_includes_tax: boolean | null
  /** El alta de un documento anulado o sustituido. */
  voided: boolean
  /** La insignia del alta no vigente: «Anulada», «Sustituida», «Dado de baja»… (null si está vigente). */
  voided_label: string | null
  link: ClaimTimelineLink | null
}

/** `GET claims/{id}/timeline`: los eventos del más reciente al más antiguo (lo ordena la API). */
export interface ClaimTimeline {
  categories: { value: ClaimTimelineCategoryValue; label: string }[]
  events: ClaimTimelineEvent[]
}

export const claimTimelineApi = {
  get: (claimId: number) => getData<ClaimTimeline>(`/claims/${claimId}/timeline`),
}

export function timelineLinkPath(link: ClaimTimelineLink): string {
  switch (link.kind) {
    case 'budget':
      return `/budgets/${link.id}`
    case 'work_order':
      return `/work-orders/${link.id}`
    case 'invoice':
      return `/invoices/${link.id}`
    case 'delivery':
      return `/vehicle-deliveries/${link.id}`
  }
}
