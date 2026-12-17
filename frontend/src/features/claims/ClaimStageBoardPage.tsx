import { useState } from 'react'
import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconArrowLeft } from '@tabler/icons-react'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { EmptyState, ErrorState, LoadingState } from '@/components/ui/States'
import { useAuth } from '@/features/auth/useAuth'
import { ClaimStageBadge } from '@/features/claims/ClaimStageCard'
import { CLAIM_STAGES, claimStagesApi, type ClaimStageBoardFilters, type ClaimStageBoardRow, type ClaimStageValue } from '@/features/claims/stages'
import { insurersApi } from '@/features/insurers/api'
import { formatDate } from '@/lib/format'

const NO_STAGE = 'none'

/** Columnas del tablero: "Sin etapa" y las del catálogo, en su orden. La API ya ordena las filas dentro de cada una. */
const COLUMNS: { key: ClaimStageValue | typeof NO_STAGE; label: string }[] = [
  { key: NO_STAGE, label: 'Sin etapa' },
  ...Object.entries(CLAIM_STAGES).map(([key, { label }]) => ({ key: key as ClaimStageValue, label })),
]

function BoardCard({ row }: { row: ClaimStageBoardRow }) {
  const { can } = useAuth()
  const current = row.current
  const title = `${row.claim.code}${row.claim.plate ? ` · ${row.claim.plate}` : ''}`

  return (
    <div className={`card card-sm mb-2${row.follow_up_overdue ? ' border-danger' : ''}`}>
      <div className="card-body">
        <div className="fw-bold">{can('claims.show') ? <Link to={`/claims/${row.claim.id}`}>{title}</Link> : title}</div>
        <div className="small text-secondary">{row.claim.insurer?.name ?? '—'}</div>
        {current && (
          <div className="small mt-1">
            {current.assigned_to?.name ?? '—'} · {current.days === 1 ? '1 día' : `${current.days} días`}
            {current.waiting_on && <div className="text-secondary">Se espera a: {current.waiting_on.label}</div>}
          </div>
        )}
        {current?.next_follow_up_date && (
          <div className={`small mt-1${row.follow_up_overdue ? ' text-danger fw-bold' : ''}`}>
            Seguimiento: {formatDate(current.next_follow_up_date)}
            {row.follow_up_overdue && ' · atrasado'}
          </div>
        )}
        {row.stage_mismatch && row.suggested_stage && (
          <div className="small mt-1 text-info">Sugerida: {row.suggested_stage.label}</div>
        )}
        {row.authorization_expired && <span className="badge bg-red-lt mt-1">Autorización vencida</span>}
      </div>
    </div>
  )
}

/**
 * Tablero de siniestros (SIN-02, regla 13): los abiertos agrupados por su etapa abierta, con los seguimientos
 * atrasados primero. Solo consulta: la etapa se registra en la ficha del siniestro.
 */
export function ClaimStageBoardPage() {
  const { can, user } = useAuth()
  const [mine, setMine] = useState(false)
  const [insurerId, setInsurerId] = useState('')
  const [overdue, setOverdue] = useState(false)

  const filters: ClaimStageBoardFilters = {
    ...(mine && user ? { assigned_to: user.id } : {}),
    ...(insurerId ? { insurer_id: Number(insurerId) } : {}),
    ...(overdue ? { overdue: 1 } : {}),
  }
  const query = useQuery({
    queryKey: ['claim-stages', 'board', filters],
    queryFn: () => claimStagesApi.board(filters),
    placeholderData: keepPreviousData,
  })
  const insurers = useQuery({
    queryKey: ['insurers', 'options'],
    queryFn: () => insurersApi.list({ per_page: 100 }),
    enabled: can('insurers.index'),
  })

  const rows = query.data ?? []
  const byColumn = (key: string) => rows.filter((row) => (row.current?.stage.value ?? NO_STAGE) === key)

  return (
    <>
      <PageHeader
        pretitle="Siniestros"
        title="Tablero de siniestros"
        actions={
          <Link to="/claims" className="btn btn-link">
            <IconArrowLeft size={18} className="me-1" aria-hidden="true" />
            Siniestros
          </Link>
        }
      />
      <PageBody>
        <div className="d-flex flex-wrap align-items-center gap-2 mb-3">
          <div className="btn-group" role="group" aria-label="Responsable">
            <button type="button" className={`btn btn-sm ${mine ? 'btn-outline-secondary' : 'btn-secondary'}`} onClick={() => setMine(false)} aria-pressed={!mine}>
              Todos
            </button>
            <button type="button" className={`btn btn-sm ${mine ? 'btn-secondary' : 'btn-outline-secondary'}`} onClick={() => setMine(true)} aria-pressed={mine}>
              Míos
            </button>
          </div>
          {insurers.data && (
            <select className="form-select form-select-sm w-auto" aria-label="Filtrar por aseguradora" value={insurerId} onChange={(event) => setInsurerId(event.target.value)}>
              <option value="">Todas las aseguradoras</option>
              {insurers.data.items.map((insurer) => (
                <option key={insurer.id} value={insurer.id}>
                  {insurer.client?.display_name ?? insurer.code}
                </option>
              ))}
            </select>
          )}
          <label className="form-check form-switch mb-0">
            <input className="form-check-input" type="checkbox" checked={overdue} onChange={(event) => setOverdue(event.target.checked)} />
            <span className="form-check-label">Solo seguimientos atrasados</span>
          </label>
          <span className="text-secondary small ms-auto">{rows.length === 1 ? '1 siniestro abierto' : `${rows.length} siniestros abiertos`}</span>
        </div>
        {!query.data ? (
          <div className="card">{query.error ? <ErrorState error={query.error} onRetry={() => void query.refetch()} /> : <LoadingState />}</div>
        ) : rows.length === 0 ? (
          <div className="card">
            <EmptyState message="No hay siniestros abiertos con estos filtros." />
          </div>
        ) : (
          <div className="d-flex gap-3 overflow-auto pb-2">
            {COLUMNS.map((column) => {
              const items = byColumn(column.key)
              return (
                <section key={column.key} className="flex-shrink-0" style={{ width: '17rem' }} aria-label={column.label}>
                  <div className="d-flex align-items-center justify-content-between mb-2">
                    {column.key === NO_STAGE ? <span className="badge bg-secondary-lt">{column.label}</span> : <ClaimStageBadge stage={column.key} />}
                    <span className="text-secondary small">{items.length}</span>
                  </div>
                  {items.map((row) => (
                    <BoardCard key={row.claim.id} row={row} />
                  ))}
                </section>
              )
            })}
          </div>
        )}
      </PageBody>
    </>
  )
}
