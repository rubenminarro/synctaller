import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { IconArrowsExchange, IconCircleCheck, IconPencil } from '@tabler/icons-react'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import type { Claim } from '@/features/claims/api'
import { ClaimStageModal } from '@/features/claims/ClaimStageForms'
import { CLAIM_STAGES, claimStagesApi, type ClaimStageEvent, type ClaimStageValue } from '@/features/claims/stages'
import { formatDate, formatDateTime } from '@/lib/format'
import { useApiMutation } from '@/lib/useApiMutation'

function days(count: number): string {
  return count === 1 ? '1 día' : `${count} días`
}

/** Insignia de una etapa con el color del catálogo. */
export function ClaimStageBadge({ stage }: { stage: ClaimStageValue }) {
  return <StatusBadge value={stage} map={CLAIM_STAGES} />
}

type Modal = { kind: 'new'; stage?: ClaimStageValue } | { kind: 'edit'; event: ClaimStageEvent } | null

/**
 * Etapa del siniestro (SIN-02): la abierta, la sugerida si es distinta y el historial. Registrar, editar y cerrar solo
 * con el siniestro abierto y el permiso; la API vuelve a validarlo. Ninguna etapa cambia el estado del siniestro.
 */
export function ClaimStageCard({ claim }: { claim: Claim }) {
  const { can } = useAuth()
  const [modal, setModal] = useState<Modal>(null)
  const [closing, setClosing] = useState(false)
  const query = useQuery({ queryKey: ['claim-stages', 'claim', claim.id], queryFn: () => claimStagesApi.list(claim.id) })
  const open = claim.status.value === 'open'
  const current = query.data?.current ?? null

  const close = useApiMutation(() => claimStagesApi.close(claim.id, current?.id ?? 0), {
    invalidate: [['claims'], ['claim-stages']],
    successMessage: 'Etapa cerrada.',
    onSuccess: () => setClosing(false),
  })

  const canStore = open && can('claim-stages.store')
  const canUpdate = open && can('claim-stages.update') && current !== null

  return (
    <div className="card">
      <div className="card-header">
        <h3 className="card-title">Etapa</h3>
        <div className="card-actions btn-list">
          {canUpdate && current && (
            <>
              <button type="button" className="btn btn-sm btn-outline-secondary" onClick={() => setModal({ kind: 'edit', event: current })}>
                <IconPencil size={16} className="me-1" aria-hidden="true" />
                Editar
              </button>
              <button type="button" className="btn btn-sm btn-outline-secondary" onClick={() => setClosing(true)}>
                <IconCircleCheck size={16} className="me-1" aria-hidden="true" />
                Cerrar etapa
              </button>
            </>
          )}
          {canStore && (
            <button type="button" className="btn btn-sm btn-primary" onClick={() => setModal({ kind: 'new' })}>
              <IconArrowsExchange size={16} className="me-1" aria-hidden="true" />
              Cambiar etapa
            </button>
          )}
        </div>
      </div>
      {!query.data ? (
        query.error ? <ErrorState error={query.error} onRetry={() => void query.refetch()} /> : <LoadingState />
      ) : (
        <>
          <div className="card-body">
            {current ? (
              <dl className="row mb-0">
                <dt className="col-5 col-md-3">Etapa</dt>
                <dd className="col-7 col-md-9">
                  <ClaimStageBadge stage={current.stage.value} /> <span className="text-secondary small">desde {formatDateTime(current.started_at)} · {days(current.days)}</span>
                </dd>
                <dt className="col-5 col-md-3">Responsable</dt>
                <dd className="col-7 col-md-9">{current.assigned_to?.name ?? '—'}</dd>
                <dt className="col-5 col-md-3">Se espera a</dt>
                <dd className="col-7 col-md-9">{current.waiting_on?.label ?? '—'}</dd>
                <dt className="col-5 col-md-3">Próximo seguimiento</dt>
                <dd className="col-7 col-md-9">
                  {current.next_follow_up_date ? (
                    <span className={current.follow_up_overdue ? 'text-danger fw-bold' : undefined}>
                      {formatDate(current.next_follow_up_date)}
                      {current.follow_up_overdue && ' · atrasado'}
                    </span>
                  ) : (
                    '—'
                  )}
                </dd>
                {current.notes && (
                  <>
                    <dt className="col-5 col-md-3">Notas</dt>
                    <dd className="col-7 col-md-9" style={{ whiteSpace: 'pre-line' }}>
                      {current.notes}
                    </dd>
                  </>
                )}
                {current.documents.length > 0 && (
                  <>
                    <dt className="col-5 col-md-3">Documentos</dt>
                    <dd className="col-7 col-md-9 mb-0">
                      {current.documents.map((document) => (
                        <div key={document.id} className={document.deleted ? 'text-secondary text-decoration-line-through' : undefined}>
                          {document.type.label} · {document.original_name}
                        </div>
                      ))}
                    </dd>
                  </>
                )}
              </dl>
            ) : (
              <p className="text-secondary mb-0">{open ? 'Sin etapa registrada.' : 'El siniestro no está abierto: no tiene etapa abierta.'}</p>
            )}
            {query.data.stage_mismatch && query.data.suggested_stage && (
              <div className="alert alert-info mt-3 mb-0 d-flex flex-wrap align-items-center gap-2">
                <span>
                  El sistema sugiere: <strong>{query.data.suggested_stage.label}</strong>
                </span>
                {canStore && (
                  <button type="button" className="btn btn-sm btn-outline-primary ms-auto" onClick={() => setModal({ kind: 'new', stage: query.data.suggested_stage?.value })}>
                    Registrar la sugerida
                  </button>
                )}
              </div>
            )}
          </div>
          {query.data.events.length > 0 && (
            <div className="table-responsive">
              <table className="table table-vcenter card-table">
                <thead>
                  <tr>
                    <th>Etapa</th>
                    <th>Inicio</th>
                    <th>Fin</th>
                    <th>Duración</th>
                    <th>Responsable</th>
                  </tr>
                </thead>
                <tbody>
                  {query.data.events.map((event) => (
                    <tr key={event.id}>
                      <td>
                        <ClaimStageBadge stage={event.stage.value} />
                      </td>
                      <td className="text-nowrap">{formatDateTime(event.started_at)}</td>
                      <td className="text-nowrap">
                        {event.ended_at ? (
                          <>
                            {formatDateTime(event.ended_at)}
                            <div className="small text-secondary">{event.end_reason?.label}</div>
                          </>
                        ) : (
                          <span className="text-secondary">Abierta</span>
                        )}
                      </td>
                      <td className="text-nowrap">{days(event.days)}</td>
                      <td>{event.assigned_to?.name ?? '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </>
      )}
      {modal?.kind === 'new' && <ClaimStageModal claimId={claim.id} initialStage={modal.stage} onClose={() => setModal(null)} />}
      {modal?.kind === 'edit' && <ClaimStageModal claimId={claim.id} event={modal.event} onClose={() => setModal(null)} />}
      <ConfirmDialog
        open={closing}
        title="Cerrar etapa"
        message={
          <>
            ¿Cerrar la etapa <strong>{current?.stage.label}</strong> sin abrir otra? El siniestro sigue abierto.
          </>
        }
        confirmLabel="Cerrar etapa"
        isLoading={close.isPending}
        error={close.error}
        onConfirm={() => close.mutate()}
        onClose={() => setClosing(false)}
      />
    </div>
  )
}
