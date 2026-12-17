import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { FormField, SelectField, TextareaField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { useAuth } from '@/features/auth/useAuth'
import { claimsApi } from '@/features/claims/api'
import {
  CLAIM_STAGE_WAITING_ON,
  CLAIM_STAGES,
  EMPTY_CLAIM_STAGE,
  claimStageFormValues,
  claimStagesApi,
  claimStageUpdateInput,
  newClaimStageInput,
  type ClaimStageEvent,
  type ClaimStageFormValues,
  type ClaimStageValue,
  type ClaimStageWaitingOn,
} from '@/features/claims/stages'
import { todayInput } from '@/lib/format'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

interface ClaimStageModalProps {
  claimId: number
  /** Con `event`, edita la etapa abierta; sin él, registra una nueva (cierra la abierta). */
  event?: ClaimStageEvent
  /** Etapa precargada (la sugerida). */
  initialStage?: ClaimStageValue
  onClose: () => void
}

/**
 * Alta y edición de una etapa del siniestro (SIN-02, reglas 2 a 6). Al editar, la etapa y el inicio quedan fijos. Los
 * documentos se eligen entre los del siniestro (P-6). La API valida todo; acá solo se arma el cuerpo.
 */
export function ClaimStageModal({ claimId, event, initialStage, onClose }: ClaimStageModalProps) {
  const { can } = useAuth()
  const editing = event !== undefined
  const [values, setValues] = useState<ClaimStageFormValues>(() =>
    event ? claimStageFormValues(event) : { ...EMPTY_CLAIM_STAGE, stage: initialStage ?? '' },
  )
  const set = <K extends keyof ClaimStageFormValues>(field: K, value: ClaimStageFormValues[K]) => setValues((current) => ({ ...current, [field]: value }))

  const assignees = useQuery({ queryKey: ['claim-stages', 'assignees'], queryFn: claimStagesApi.assignees, staleTime: 5 * 60_000 })
  const documents = useQuery({
    queryKey: ['claims', claimId, 'documents'],
    queryFn: () => claimsApi.documents(claimId),
    enabled: can('claim-documents.index'),
  })
  const available = documents.data ?? []

  const mutation = useApiMutation(
    () => (event ? claimStagesApi.update(claimId, event.id, claimStageUpdateInput(values)) : claimStagesApi.create(claimId, newClaimStageInput(values))),
    {
      invalidate: [['claims'], ['claim-stages']],
      successMessage: editing ? 'Etapa actualizada.' : 'Etapa registrada.',
      onSuccess: onClose,
    },
  )
  const errors = validationErrors(mutation.error)

  const toggleDocument = (id: number) =>
    set('document_ids', values.document_ids.includes(id) ? values.document_ids.filter((current) => current !== id) : [...values.document_ids, id])

  return (
    <FormModal
      title={editing ? `Editar etapa · ${event.stage.label}` : 'Cambiar etapa'}
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
      submitLabel={editing ? 'Guardar' : 'Registrar etapa'}
      size="lg"
    >
      <div className="row">
        {!editing && (
          <>
            <div className="col-md-6">
              <SelectField label="Etapa" name="stage" required value={values.stage} onChange={(e) => set('stage', e.target.value as ClaimStageValue)} errors={errors}>
                <option value="">Elegir…</option>
                {Object.entries(CLAIM_STAGES).map(([value, { label }]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
              </SelectField>
            </div>
            <div className="col-md-6">
              <TextField
                label="Inicio"
                name="started_at"
                type="datetime-local"
                value={values.started_at}
                max={`${todayInput()}T23:59`}
                onChange={(e) => set('started_at', e.target.value)}
                errors={errors}
                hint="Vacío: ahora. La etapa abierta se cierra con este inicio."
              />
            </div>
          </>
        )}
        <div className="col-md-6">
          <SelectField label="Responsable" name="assigned_to" value={values.assigned_to} onChange={(e) => set('assigned_to', e.target.value)} errors={errors}>
            {!editing && <option value="">Yo</option>}
            {(assignees.data ?? []).map((user) => (
              <option key={user.id} value={user.id}>
                {user.name}
              </option>
            ))}
          </SelectField>
        </div>
        <div className="col-md-6">
          <SelectField label="A quién se espera" name="waiting_on" value={values.waiting_on} onChange={(e) => set('waiting_on', e.target.value as ClaimStageWaitingOn | '')} errors={errors}>
            <option value="">Sin indicar</option>
            {Object.entries(CLAIM_STAGE_WAITING_ON).map(([value, label]) => (
              <option key={value} value={value}>
                {label}
              </option>
            ))}
          </SelectField>
        </div>
        <div className="col-md-6">
          <TextField
            label="Próximo seguimiento"
            name="next_follow_up_date"
            type="date"
            min={todayInput()}
            value={values.next_follow_up_date}
            onChange={(e) => set('next_follow_up_date', e.target.value)}
            errors={errors}
          />
        </div>
        <div className="col-12">
          <TextareaField
            label="Notas"
            name="notes"
            rows={3}
            maxLength={5000}
            required={values.stage === 'other'}
            value={values.notes}
            onChange={(e) => set('notes', e.target.value)}
            errors={errors}
            hint={values.stage === 'other' ? 'Obligatorias en la etapa "Otra".' : undefined}
          />
        </div>
        {can('claim-documents.index') && (
          <div className="col-12">
            <FormField label="Documentos que la respaldan" error={errors?.document_ids}>
              {available.length === 0 ? (
                <div className="text-secondary small">El siniestro no tiene documentos.</div>
              ) : (
                available.map((document) => (
                  <label key={document.id} className="form-check">
                    <input
                      type="checkbox"
                      className="form-check-input"
                      checked={values.document_ids.includes(document.id)}
                      onChange={() => toggleDocument(document.id)}
                    />
                    <span className="form-check-label">
                      {document.type.label} · {document.original_name}
                    </span>
                  </label>
                ))
              )}
            </FormField>
          </div>
        )}
      </div>
    </FormModal>
  )
}
