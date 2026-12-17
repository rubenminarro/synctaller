import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { IconSend } from '@tabler/icons-react'
import { FormField, SelectField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { PhotoGallery } from '@/components/ui/PhotoGallery'
import { LoadingState } from '@/components/ui/States'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { BUDGET_STATUS, budgetsApi, hasInsurerItems, type Budget, type BudgetInsurerSendInput, type BudgetLinkState } from '@/features/budgets/api'
import { diagnosticsApi, SEVERITY } from '@/features/diagnostics/api'
import { CLIENT_DECISION_CHANNELS, type ClientDecisionChannel } from '@/features/work-orders/api'
import { formatDate, formatMoney, todayInput } from '@/lib/format'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'
import type { ValidationErrors } from '@/types/api'

/** Presupuestos que pueden ser padre: iniciales aprobados de la recepción (regla 3; el backend lo vuelve a validar). */
function useParentCandidates(receptionId: number, excludeId?: number) {
  const params = { reception_id: receptionId, kind: 'initial', status: 'approved', per_page: 50 }
  const query = useQuery({
    queryKey: ['budgets', params],
    queryFn: () => budgetsApi.list(params),
  })

  return (query.data?.items ?? []).filter((budget) => budget.id !== excludeId)
}

/** Ítems de los diagnósticos no cancelados de la recepción, para elegir el daño que motiva el presupuesto. */
function useReceptionDiagnosticItems(receptionId: number, enabled: boolean) {
  return useQuery({
    queryKey: ['diagnostics', 'reception-items', receptionId],
    enabled,
    queryFn: async () => {
      const page = await diagnosticsApi.list({ reception_id: receptionId, per_page: 50 })
      const open = page.items.filter((diagnostic) => diagnostic.status !== 'cancelled')
      const details = await Promise.all(open.map((diagnostic) => diagnosticsApi.show(diagnostic.id)))

      return details.flatMap((diagnostic) => (diagnostic.items ?? []).map((item) => ({ ...item, diagnosticId: diagnostic.id })))
    },
  })
}

/** Campos de tipo (inicial o complementario de…) y daño del diagnóstico, en el alta y en la edición del borrador. */
export function BudgetLinkFields({
  receptionId,
  budgetId,
  value,
  onChange,
  errors,
}: {
  receptionId: number
  budgetId?: number
  value: BudgetLinkState
  onChange: (value: BudgetLinkState) => void
  errors: ValidationErrors
}) {
  const { can } = useAuth()
  const parents = useParentCandidates(receptionId, budgetId)
  const canSeeDiagnostics = can('diagnostics.index') && can('diagnostics.show')
  const diagnosticItems = useReceptionDiagnosticItems(receptionId, canSeeDiagnostics)
  // Un padre ya elegido que dejó de ser candidato sigue visible para poder cambiarlo.
  const showKind = parents.length > 0 || value.parentId !== ''

  const toggle = (id: number) =>
    onChange({
      ...value,
      diagnosticItemIds: value.diagnosticItemIds.includes(id) ? value.diagnosticItemIds.filter((item) => item !== id) : [...value.diagnosticItemIds, id],
    })

  return (
    <>
      {showKind && (
        <SelectField
          label="Tipo"
          name="parent_budget_id"
          value={value.parentId}
          onChange={(event) => onChange({ ...value, parentId: event.target.value })}
          errors={errors}
          hint="Un complementario cubre un trabajo o daño adicional de un presupuesto ya aprobado, con su propia aceptación, autorización y OT."
        >
          <option value="">Inicial</option>
          {parents.map((budget) => (
            <option key={budget.id} value={budget.id}>
              Complementario de {budget.code}
            </option>
          ))}
        </SelectField>
      )}
      {canSeeDiagnostics && (
        <FormField label="Daño del diagnóstico que lo motiva" error={errors.diagnostic_item_ids} hint="Opcional. Sus fotos se ven en el presupuesto.">
          {diagnosticItems.isLoading ? (
            <LoadingState />
          ) : (diagnosticItems.data ?? []).length === 0 ? (
            <div className="small text-secondary">La recepción no tiene ítems de diagnóstico.</div>
          ) : (
            <div>
              {diagnosticItems.data?.map((item) => (
                <label key={item.id} className="form-check">
                  <input className="form-check-input" type="checkbox" checked={value.diagnosticItemIds.includes(item.id)} onChange={() => toggle(item.id)} />
                  <span className="form-check-label">
                    {item.title} <span className="small text-secondary">· diagnóstico #{item.diagnosticId}</span>
                  </span>
                </label>
              ))}
            </div>
          )}
        </FormField>
      )}
    </>
  )
}

/** Tipo del presupuesto en la ficha: el inicial del que cuelga, o sus complementarios. */
export function BudgetKindInfo({ budget }: { budget: Budget }) {
  const { can } = useAuth()
  const supplements = budget.supplements ?? []

  return (
    <>
      <dt className="col-5">Tipo</dt>
      <dd className="col-7">
        {budget.kind.label}
        {budget.parent && (
          <div className="small">
            de {can('budgets.show') ? <Link to={`/budgets/${budget.parent.id}`}>{budget.parent.code}</Link> : budget.parent.code}
          </div>
        )}
      </dd>
      {supplements.length > 0 && (
        <>
          <dt className="col-5">Complementarios</dt>
          <dd className="col-7">
            {supplements.map((supplement) => (
              <div key={supplement.id} className="small">
                {can('budgets.show') ? <Link to={`/budgets/${supplement.id}`}>{supplement.code}</Link> : supplement.code}{' '}
                <StatusBadge value={supplement.status} map={BUDGET_STATUS} /> {formatMoney(supplement.total)}
              </div>
            ))}
          </dd>
        </>
      )}
    </>
  )
}

/** Daño del diagnóstico que motiva el presupuesto, con las fotos de cada ítem (solo lectura). */
export function DiagnosticDamageCard({ budget }: { budget: Budget }) {
  const items = budget.diagnostic_items ?? []
  if (items.length === 0) return null

  return (
    <div className="card mt-3">
      <div className="card-header">
        <h3 className="card-title">Daño del diagnóstico</h3>
      </div>
      <div className="card-body">
        {items.map((item) => (
          <DiagnosticDamageItem key={item.id} item={item} />
        ))}
      </div>
    </div>
  )
}

function DiagnosticDamageItem({ item }: { item: NonNullable<Budget['diagnostic_items']>[number] }) {
  const { can } = useAuth()
  const canSeePhotos = can('diagnostic-item-photos.index') && item.photos_count > 0
  const photos = useQuery({
    queryKey: ['diagnostics', 'item-photos', item.id],
    queryFn: () => diagnosticsApi.listItemPhotos(item.id),
    enabled: canSeePhotos,
  })

  return (
    <div className="mb-3">
      <div className="mb-2">
        <strong>{item.title}</strong> <StatusBadge value={item.severity} map={SEVERITY} />{' '}
        {can('diagnostics.show') ? (
          <Link to={`/diagnostics/${item.diagnostic_id}`} className="small">
            Diagnóstico #{item.diagnostic_id}
          </Link>
        ) : (
          <span className="small text-secondary">Diagnóstico #{item.diagnostic_id}</span>
        )}
      </div>
      {canSeePhotos &&
        (photos.data ? (
          <PhotoGallery photos={photos.data} invalidate={[['diagnostics']]} />
        ) : (
          <LoadingState />
        ))}
      {item.photos_count === 0 && <div className="small text-secondary">Sin fotos.</div>}
    </div>
  )
}

/**
 * Envío a la aseguradora (SIN-01, reglas 7 a 11). Solo con un siniestro abierto e ítems de la aseguradora; se corrige hasta
 * que se registra la primera autorización. "Sin dato" si no se registró.
 */
export function InsurerSendInfo({ budget, hasOpenClaim }: { budget: Budget; hasOpenClaim: boolean }) {
  const { can } = useAuth()
  const [registering, setRegistering] = useState(false)
  const insurerLines = hasInsurerItems(budget)
  if (!insurerLines || (budget.status !== 'sent' && budget.status !== 'approved' && budget.insurer_sent_at === null)) return null

  const locked = budget.insurer_sent_at !== null && Boolean(budget.insurer_authorization)
  const canRegister =
    can('insurer-authorizations.store') && hasOpenClaim && (budget.status === 'sent' || budget.status === 'approved') && !locked

  return (
    <div className="card mt-3">
      <div className="card-body small">
        <div className="d-flex align-items-center gap-2">
          <div className="flex-fill">
            Envío a la aseguradora:{' '}
            {budget.insurer_sent_at ? (
              <>
                <strong>{formatDate(budget.insurer_sent_at)}</strong>
                {budget.insurer_sent_channel && ` · ${budget.insurer_sent_channel.label}`}
                {budget.insurer_sent_by && <span className="text-secondary"> · {budget.insurer_sent_by.name}</span>}
              </>
            ) : (
              <span className="text-secondary">sin dato</span>
            )}
          </div>
          {canRegister && (
            <button type="button" className="btn btn-outline-primary btn-sm" onClick={() => setRegistering(true)}>
              <IconSend size={16} className="me-1" aria-hidden="true" />
              {budget.insurer_sent_at ? 'Corregir' : 'Registrar envío'}
            </button>
          )}
        </div>
      </div>
      {registering && <InsurerSendModal budget={budget} onClose={() => setRegistering(false)} />}
    </div>
  )
}

export function InsurerSendModal({ budget, onClose }: { budget: Budget; onClose: () => void }) {
  const [sentAt, setSentAt] = useState(budget.insurer_sent_at ?? todayInput())
  const [channel, setChannel] = useState<ClientDecisionChannel | ''>(budget.insurer_sent_channel?.value ?? '')
  const mutation = useApiMutation((body: BudgetInsurerSendInput) => budgetsApi.insurerSent(budget.id, body), {
    invalidate: [['budgets'], ['claims']],
    successMessage: 'Envío a la aseguradora registrado.',
    onSuccess: onClose,
  })
  const errors = validationErrors(mutation.error)

  return (
    <FormModal
      title={`Envío a la aseguradora · ${budget.code}`}
      onClose={onClose}
      onSubmit={() => mutation.mutate({ sent_at: sentAt, channel: channel === '' ? null : channel })}
      isSubmitting={mutation.isPending}
    >
      <p className="text-secondary">Se puede corregir hasta que se registra la primera autorización de la aseguradora.</p>
      <TextField
        label="Fecha de envío"
        name="sent_at"
        type="date"
        required
        max={todayInput()}
        value={sentAt}
        onChange={(event) => setSentAt(event.target.value)}
        errors={errors}
      />
      <SelectField label="Medio" name="channel" value={channel} onChange={(event) => setChannel(event.target.value as ClientDecisionChannel | '')} errors={errors}>
        <option value="">Sin indicar</option>
        {Object.entries(CLIENT_DECISION_CHANNELS).map(([value, label]) => (
          <option key={value} value={value}>
            {label}
          </option>
        ))}
      </SelectField>
    </FormModal>
  )
}
