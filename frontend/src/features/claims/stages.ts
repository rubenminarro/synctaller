import type { BadgeColor } from '@/components/ui/StatusBadge'
import { getData, patchData, postData } from '@/services/api'
import { nullIfEmpty } from '@/lib/forms'

/** Etapas del siniestro (SIN-02, docs/diseno-sin-02.md). No cambian el estado del siniestro. */
export type ClaimStageValue = 'inspection' | 'quote' | 'insurer_authorization' | 'owner_acceptance' | 'parts' | 'repair' | 'billing' | 'other'
export type ClaimStageWaitingOn = 'insurer' | 'adjuster' | 'owner' | 'supplier' | 'workshop' | 'other'

/** Orden y etiquetas del catálogo fijo (regla 1); el mismo orden del tablero. */
export const CLAIM_STAGES: Record<ClaimStageValue, { label: string; color: BadgeColor }> = {
  inspection: { label: 'Inspección del perito', color: 'cyan' },
  quote: { label: 'Presupuesto', color: 'azure' },
  insurer_authorization: { label: 'Autorización de la aseguradora', color: 'purple' },
  owner_acceptance: { label: 'Aceptación del dueño', color: 'indigo' },
  parts: { label: 'Espera de repuestos', color: 'orange' },
  repair: { label: 'Reparación', color: 'blue' },
  billing: { label: 'Facturación y entrega', color: 'green' },
  other: { label: 'Otra', color: 'secondary' },
}

export const CLAIM_STAGE_WAITING_ON: Record<ClaimStageWaitingOn, string> = {
  insurer: 'Aseguradora',
  adjuster: 'Perito',
  owner: 'Dueño',
  supplier: 'Proveedor',
  workshop: 'Taller',
  other: 'Otro',
}

interface UserRef {
  id: number
  name: string
}

type Labeled<T extends string> = { value: T; label: string }

/** `ClaimStageEventResource`. */
export interface ClaimStageEvent {
  id: number
  claim_id: number
  stage: Labeled<ClaimStageValue>
  started_at: string
  ended_at: string | null
  end_reason: Labeled<'next_stage' | 'manual' | 'claim_closed' | 'claim_cancelled'> | null
  is_open: boolean
  days: number
  assigned_to: UserRef | null
  waiting_on: Labeled<ClaimStageWaitingOn> | null
  next_follow_up_date: string | null
  follow_up_overdue: boolean
  notes: string | null
  started_by?: UserRef | null
  ended_by?: UserRef | null
  documents: { id: number; type: Labeled<string>; original_name: string; deleted: boolean }[]
}

/** `GET claims/{claim}/stages`. */
export interface ClaimStages {
  claim_status: Labeled<'open' | 'closed' | 'cancelled'>
  current: ClaimStageEvent | null
  suggested_stage: Labeled<ClaimStageValue> | null
  stage_mismatch: boolean
  follow_up_overdue: boolean
  events: ClaimStageEvent[]
}

/** Etapa abierta en el listado y el detalle del siniestro (solo con `claim-stages.index`). */
export interface ClaimCurrentStage {
  id: number
  stage: Labeled<ClaimStageValue>
  started_at: string
  assigned_to: UserRef | null
  next_follow_up_date: string | null
  follow_up_overdue: boolean
}

export interface ClaimStageBoardRow {
  claim: { id: number; code: string; claim_number: string | null; plate: string | null; insurer: { id: number; name: string | null } | null }
  current: ClaimStageEvent | null
  suggested_stage: Labeled<ClaimStageValue> | null
  stage_mismatch: boolean
  follow_up_overdue: boolean
  /** SIN-03, regla 6: alguna autorización vigente venció antes de empezar la OT. Solo informa. */
  authorization_expired: boolean
}

export type ClaimStageBoardFilters = {
  assigned_to?: number
  insurer_id?: number
  overdue?: 1
}

export interface ClaimStageFormValues {
  stage: ClaimStageValue | ''
  started_at: string
  assigned_to: string
  waiting_on: ClaimStageWaitingOn | ''
  next_follow_up_date: string
  notes: string
  document_ids: number[]
}

export const EMPTY_CLAIM_STAGE: ClaimStageFormValues = {
  stage: '',
  started_at: '',
  assigned_to: '',
  waiting_on: '',
  next_follow_up_date: '',
  notes: '',
  document_ids: [],
}

/** Valores del formulario para editar la etapa abierta (la etapa y el inicio no se editan, regla 6). */
export function claimStageFormValues(event: ClaimStageEvent): ClaimStageFormValues {
  return {
    stage: event.stage.value,
    started_at: '',
    assigned_to: event.assigned_to ? String(event.assigned_to.id) : '',
    waiting_on: event.waiting_on?.value ?? '',
    next_follow_up_date: event.next_follow_up_date ?? '',
    notes: event.notes ?? '',
    document_ids: event.documents.filter((document) => !document.deleted).map((document) => document.id),
  }
}

/** Cuerpo del alta: vacíos fuera (inicio vacío = ahora; responsable vacío = quien registra). */
export function newClaimStageInput(values: ClaimStageFormValues) {
  return {
    stage: values.stage,
    ...(values.started_at ? { started_at: values.started_at } : {}),
    ...(values.assigned_to ? { assigned_to: Number(values.assigned_to) } : {}),
    waiting_on: values.waiting_on || null,
    next_follow_up_date: values.next_follow_up_date || null,
    notes: nullIfEmpty(values.notes),
    document_ids: values.document_ids,
  }
}

/** Cuerpo de la edición: solo los campos editables. */
export function claimStageUpdateInput(values: ClaimStageFormValues) {
  return {
    ...(values.assigned_to ? { assigned_to: Number(values.assigned_to) } : {}),
    waiting_on: values.waiting_on || null,
    next_follow_up_date: values.next_follow_up_date || null,
    notes: nullIfEmpty(values.notes),
    document_ids: values.document_ids,
  }
}

export const claimStagesApi = {
  list: (claimId: number) => getData<ClaimStages>(`/claims/${claimId}/stages`),
  create: (claimId: number, body: ReturnType<typeof newClaimStageInput>) => postData<ClaimStageEvent>(`/claims/${claimId}/stages`, body),
  update: (claimId: number, stageId: number, body: ReturnType<typeof claimStageUpdateInput>) =>
    patchData<ClaimStageEvent>(`/claims/${claimId}/stages/${stageId}`, body),
  close: (claimId: number, stageId: number) => postData<ClaimStageEvent>(`/claims/${claimId}/stages/${stageId}/close`),
  board: (filters: ClaimStageBoardFilters) => getData<ClaimStageBoardRow[]>('/claim-stages/board', filters),
  assignees: () => getData<UserRef[]>('/claim-stages/assignees'),
}
