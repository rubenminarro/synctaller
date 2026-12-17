import type { ClaimDocumentType } from '@/features/claims/api'
import type { ClaimStageValue } from '@/features/claims/stages'
import { nullIfEmpty } from '@/lib/forms'
import { getData, putData } from '@/services/api'

/** Marca de un requisito de la aseguradora en el siniestro (SIN-03, regla 14). `pending` es la falta de marca. */
export type ClaimRequirementStatus = 'pending' | 'done' | 'not_applicable'

export const CLAIM_REQUIREMENT_STATUS: Record<ClaimRequirementStatus, { label: string; className: string }> = {
  pending: { label: 'Pendiente', className: 'bg-yellow-lt' },
  done: { label: 'Cumplido', className: 'bg-green-lt' },
  not_applicable: { label: 'No corresponde', className: 'bg-secondary-lt' },
}

/** Fila de `GET claims/{id}/requirements`: el requisito con su marca en el siniestro. */
export interface ClaimRequirementRow {
  requirement: { id: number; name: string; description: string | null; stage: { value: ClaimStageValue; label: string } | null; is_active: boolean }
  status: { value: ClaimRequirementStatus; label: string }
  notes: string | null
  document: { id: number; original_name: string; type: { value: ClaimDocumentType; label: string } } | null
  checked_by: { id: number; name: string } | null
  checked_at: string | null
}

export interface ClaimRequirements {
  claim_status: { value: 'open' | 'closed' | 'cancelled'; label: string }
  pending_count: number
  /** Los de la etapa abierta primero; después por etapa y sin etapa al final (lo ordena la API). */
  requirements: ClaimRequirementRow[]
}

export interface ClaimRequirementMarkValues {
  status: ClaimRequirementStatus
  notes: string
  claim_document_id: string
}

/** Cuerpo de `PUT claims/{id}/requirements/{requirement}`: notas y documento vacíos como null. */
export function requirementMarkInput(values: ClaimRequirementMarkValues) {
  return {
    status: values.status,
    notes: nullIfEmpty(values.notes),
    claim_document_id: values.claim_document_id === '' ? null : Number(values.claim_document_id),
  }
}

export const claimRequirementsApi = {
  list: (claimId: number) => getData<ClaimRequirements>(`/claims/${claimId}/requirements`),
  mark: (claimId: number, requirementId: number, body: ReturnType<typeof requirementMarkInput>) =>
    putData<ClaimRequirementRow>(`/claims/${claimId}/requirements/${requirementId}`, body),
}
