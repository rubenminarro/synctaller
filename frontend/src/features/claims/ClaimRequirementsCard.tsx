import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { IconChecklist } from '@tabler/icons-react'
import { FormModal } from '@/components/ui/FormModal'
import { SelectField, TextareaField } from '@/components/ui/FormField'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { useAuth } from '@/features/auth/useAuth'
import { claimsApi, type Claim } from '@/features/claims/api'
import {
  CLAIM_REQUIREMENT_STATUS,
  claimRequirementsApi,
  requirementMarkInput,
  type ClaimRequirementMarkValues,
  type ClaimRequirementRow,
  type ClaimRequirementStatus,
} from '@/features/claims/requirements'
import { formatDateTime } from '@/lib/format'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

const INVALIDATE = (claimId: number) => [['claims', claimId, 'requirements'], ['claims', 'summary', claimId]]

/**
 * Requisitos de la aseguradora en el siniestro (SIN-03, reglas 14 a 17): una lista de control que nunca bloquea. Se
 * marca con `claims.update`, con el siniestro abierto o cerrado; cancelado, no.
 */
export function ClaimRequirementsCard({ claim }: { claim: Claim }) {
  const { can } = useAuth()
  const [marking, setMarking] = useState<{ row: ClaimRequirementRow; status: Exclude<ClaimRequirementStatus, 'pending'> } | null>(null)
  const query = useQuery({ queryKey: ['claims', claim.id, 'requirements'], queryFn: () => claimRequirementsApi.list(claim.id) })
  const canMark = can('claims.update') && claim.status.value !== 'cancelled'

  const reset = useApiMutation(
    (row: ClaimRequirementRow) => claimRequirementsApi.mark(claim.id, row.requirement.id, requirementMarkInput({ status: 'pending', notes: '', claim_document_id: '' })),
    { invalidate: INVALIDATE(claim.id), successMessage: 'Requisito pendiente otra vez.' },
  )

  const rows = query.data?.requirements ?? []

  return (
    <div className="card">
      <div className="card-header">
        <h3 className="card-title">
          <IconChecklist size={18} className="me-2 text-secondary" aria-hidden="true" />
          Requisitos de la aseguradora
        </h3>
        {query.data && query.data.pending_count > 0 && (
          <div className="card-actions">
            <span className="badge bg-yellow-lt">{query.data.pending_count === 1 ? '1 pendiente' : `${query.data.pending_count} pendientes`}</span>
          </div>
        )}
      </div>
      {query.error ? (
        <ErrorState error={query.error} onRetry={() => void query.refetch()} />
      ) : query.isLoading ? (
        <LoadingState />
      ) : rows.length === 0 ? (
        <div className="card-body text-secondary">La aseguradora no tiene requisitos cargados.</div>
      ) : (
        <div className="list-group list-group-flush">
          {rows.map((row) => (
            <div key={row.requirement.id} className="list-group-item">
              <div className="d-flex flex-wrap gap-2 align-items-start">
                <div className="flex-fill">
                  <div>
                    <span className={`badge ${CLAIM_REQUIREMENT_STATUS[row.status.value].className} me-2`}>{row.status.label}</span>
                    {row.requirement.name}
                    {row.requirement.stage && <span className="text-secondary small"> · {row.requirement.stage.label}</span>}
                  </div>
                  {row.requirement.description && <div className="small text-secondary">{row.requirement.description}</div>}
                  {row.checked_by && (
                    <div className="small text-secondary">
                      {row.checked_by.name} · {formatDateTime(row.checked_at)}
                      {row.document && ` · ${row.document.original_name}`}
                    </div>
                  )}
                  {row.notes && <div className="small">{row.notes}</div>}
                </div>
                {canMark && (
                  <div className="btn-list flex-nowrap">
                    {row.status.value !== 'done' && (
                      <button type="button" className="btn btn-sm btn-outline-success" onClick={() => setMarking({ row, status: 'done' })}>
                        Cumplido
                      </button>
                    )}
                    {row.status.value !== 'not_applicable' && (
                      <button type="button" className="btn btn-sm btn-outline-secondary" onClick={() => setMarking({ row, status: 'not_applicable' })}>
                        No corresponde
                      </button>
                    )}
                    {row.status.value !== 'pending' && (
                      <button type="button" className="btn btn-sm btn-outline-warning" disabled={reset.isPending} onClick={() => reset.mutate(row)}>
                        Pendiente
                      </button>
                    )}
                  </div>
                )}
              </div>
            </div>
          ))}
        </div>
      )}
      <div className="card-footer small text-secondary">Lista de control informativa: un requisito pendiente no bloquea ninguna operación.</div>
      {marking && <MarkRequirementModal claim={claim} row={marking.row} status={marking.status} onClose={() => setMarking(null)} />}
    </div>
  )
}

function MarkRequirementModal({
  claim,
  row,
  status,
  onClose,
}: {
  claim: Claim
  row: ClaimRequirementRow
  status: Exclude<ClaimRequirementStatus, 'pending'>
  onClose: () => void
}) {
  const [values, setValues] = useState<ClaimRequirementMarkValues>({
    status,
    notes: row.notes ?? '',
    claim_document_id: row.document ? String(row.document.id) : '',
  })
  const documents = useQuery({ queryKey: ['claims', claim.id, 'documents'], queryFn: () => claimsApi.documents(claim.id) })

  const mutation = useApiMutation(() => claimRequirementsApi.mark(claim.id, row.requirement.id, requirementMarkInput(values)), {
    invalidate: INVALIDATE(claim.id),
    successMessage: 'Requisito marcado.',
    onSuccess: onClose,
  })
  const errors = validationErrors(mutation.error)

  return (
    <FormModal
      title={`${CLAIM_REQUIREMENT_STATUS[status].label} · ${row.requirement.name}`}
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
      submitLabel="Guardar"
    >
      <TextareaField
        label="Notas"
        name="notes"
        rows={2}
        maxLength={500}
        value={values.notes}
        onChange={(event) => setValues((current) => ({ ...current, notes: event.target.value }))}
        errors={errors}
      />
      <SelectField
        label="Documento que lo respalda"
        name="claim_document_id"
        value={values.claim_document_id}
        onChange={(event) => setValues((current) => ({ ...current, claim_document_id: event.target.value }))}
        errors={errors}
        hint="Opcional, entre los documentos del siniestro. Vinculado, ya no se da de baja."
      >
        <option value="">Sin documento</option>
        {(documents.data ?? []).map((document) => (
          <option key={document.id} value={document.id}>
            {document.original_name} · {document.type.label}
          </option>
        ))}
      </SelectField>
    </FormModal>
  )
}
