import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconArrowsExchange, IconCashRegister, IconLock } from '@tabler/icons-react'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { cashRegistersApi } from '@/features/cash-registers/api'
import { CASH_SESSION_STATUS, cashSessionsApi, type CashSession } from '@/features/cash-sessions/api'
import { CashMovementFormModal, CloseCashSessionModal, OpenCashSessionModal } from '@/features/cash-sessions/CashSessionForms'
import { CashSessionDetailModal, Difference } from '@/features/cash-sessions/CashSessionDetailModal'
import { useCurrentCashSessions } from '@/features/cash-sessions/useCurrentCashSessions'
import { formatDateTime, formatGuarani } from '@/lib/format'
import { useListParams } from '@/lib/useListParams'

type Action = { kind: 'open' } | { kind: 'movement' | 'close' | 'detail'; session: CashSession }

/**
 * Caja (COB-02 a COB-04): las cajas abiertas que el usuario opera, con sus movimientos y el cierre con arqueo, y el
 * historial de sesiones. Operar exige el permiso y figurar entre los autorizados de la caja; la API lo vuelve a comprobar.
 */
export function CashSessionsPage() {
  const { can } = useAuth()
  const list = useListParams()
  const [registerId, setRegisterId] = useState('')
  const [status, setStatus] = useState('')
  const [dateFrom, setDateFrom] = useState('')
  const [dateTo, setDateTo] = useState('')
  const [action, setAction] = useState<Action | null>(null)

  const current = useCurrentCashSessions()
  const registers = useQuery({ queryKey: ['cash-registers'], queryFn: cashRegistersApi.list, enabled: can('cash-registers.index') })
  const params = { page: list.params.page, per_page: list.params.per_page, cash_register_id: registerId, status, date_from: dateFrom, date_to: dateTo }
  const query = useQuery({
    queryKey: ['cash-sessions', 'list', params],
    queryFn: () => cashSessionsApi.list(params),
    placeholderData: keepPreviousData,
  })

  const filter = (setter: (value: string) => void) => (value: string) => {
    setter(value)
    list.setPage(1)
  }

  const columns: Column<CashSession>[] = [
    {
      key: 'register',
      header: 'Caja',
      render: (session) => (
        <>
          <div className="fw-medium">{session.cash_register?.name ?? '—'}</div>
          <div className="small text-secondary">Abrió {session.opened_by?.name ?? '—'}</div>
        </>
      ),
    },
    { key: 'opened', header: 'Apertura', className: 'text-nowrap', render: (session) => formatDateTime(session.opened_at) },
    {
      key: 'closed',
      header: 'Cierre',
      className: 'text-nowrap',
      render: (session) =>
        session.closed_at ? (
          <>
            <div>{formatDateTime(session.closed_at)}</div>
            <div className="small text-secondary">{session.closed_by?.name ?? '—'}</div>
          </>
        ) : (
          '—'
        ),
    },
    { key: 'expected', header: 'Esperado', className: 'text-end text-nowrap', render: (session) => (session.expected_cash !== null ? formatGuarani(session.expected_cash) : '—') },
    { key: 'counted', header: 'Contado', className: 'text-end text-nowrap', render: (session) => (session.counted_cash !== null ? formatGuarani(session.counted_cash) : '—') },
    {
      key: 'difference',
      header: 'Diferencia',
      className: 'text-end text-nowrap',
      render: (session) => (session.difference !== null ? <Difference value={session.difference} /> : '—'),
    },
    { key: 'status', header: 'Estado', render: (session) => <StatusBadge value={session.status.value} map={CASH_SESSION_STATUS} /> },
  ]

  const sessions = current.data?.sessions ?? []

  return (
    <>
      <PageHeader
        pretitle="Caja"
        title="Sesiones de caja"
        actions={
          can('cash-sessions.open') && (
            <button type="button" className="btn btn-primary" onClick={() => setAction({ kind: 'open' })}>
              <IconCashRegister size={18} className="me-1" aria-hidden="true" />
              Abrir caja
            </button>
          )
        }
      />
      <PageBody>
        <h3 className="mb-2">Mis cajas abiertas</h3>
        {current.data && sessions.length === 0 && (
          <div className="card card-body text-secondary mb-3">
            No tiene cajas abiertas. {current.data.sessionRequired ? 'El taller exige una caja abierta para cobrar o pagar en efectivo.' : 'Los cobros y pagos quedan fuera de caja.'}
          </div>
        )}
        <div className="row row-cards mb-3">
          {sessions.map((session) => (
            <div key={session.id} className="col-md-6 col-lg-4">
              <div className="card">
                <div className="card-body">
                  <div className="d-flex align-items-center mb-2">
                    <h3 className="card-title mb-0 me-auto">{session.cash_register?.name}</h3>
                    <StatusBadge value={session.status.value} map={CASH_SESSION_STATUS} />
                  </div>
                  <div className="text-secondary small">
                    Abierta por {session.opened_by?.name ?? '—'} el {formatDateTime(session.opened_at)}
                  </div>
                  <div className="text-secondary small">Fondo inicial {formatGuarani(session.opening_amount)}</div>
                </div>
                <div className="card-footer d-flex flex-wrap gap-2">
                  {can('cash-sessions.show') && (
                    <button type="button" className="btn btn-sm" onClick={() => setAction({ kind: 'detail', session })}>
                      Ver detalle
                    </button>
                  )}
                  {can('cash-movements.store') && (
                    <button type="button" className="btn btn-sm" onClick={() => setAction({ kind: 'movement', session })}>
                      <IconArrowsExchange size={16} className="me-1" aria-hidden="true" />
                      Movimiento
                    </button>
                  )}
                  {can('cash-sessions.close') && (
                    <button type="button" className="btn btn-sm btn-outline-danger ms-auto" onClick={() => setAction({ kind: 'close', session })}>
                      <IconLock size={16} className="me-1" aria-hidden="true" />
                      Cerrar caja
                    </button>
                  )}
                </div>
              </div>
            </div>
          ))}
        </div>

        <DataTable
          title="Historial de sesiones"
          columns={columns}
          rows={query.data?.items}
          rowKey={(session) => session.id}
          isLoading={query.isFetching}
          error={query.error}
          onRetry={() => void query.refetch()}
          pagination={query.data?.pagination}
          onPageChange={list.setPage}
          emptyMessage="No hay sesiones de caja."
          onRowClick={can('cash-sessions.show') ? (session) => setAction({ kind: 'detail', session }) : undefined}
          toolbar={
            <>
              {registers.data && (
                <select
                  className="form-select form-select-sm w-auto"
                  aria-label="Filtrar por caja"
                  value={registerId}
                  onChange={(event) => filter(setRegisterId)(event.target.value)}
                >
                  <option value="">Todas las cajas</option>
                  {registers.data.map((register) => (
                    <option key={register.id} value={register.id}>
                      {register.name}
                    </option>
                  ))}
                </select>
              )}
              <select className="form-select form-select-sm w-auto" aria-label="Filtrar por estado" value={status} onChange={(event) => filter(setStatus)(event.target.value)}>
                <option value="">Todos los estados</option>
                {Object.entries(CASH_SESSION_STATUS).map(([value, { label }]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
              </select>
              <input
                type="date"
                className="form-control form-control-sm w-auto"
                aria-label="Desde"
                title="Desde"
                value={dateFrom}
                max={dateTo || undefined}
                onChange={(event) => filter(setDateFrom)(event.target.value)}
              />
              <input
                type="date"
                className="form-control form-control-sm w-auto"
                aria-label="Hasta"
                title="Hasta"
                value={dateTo}
                min={dateFrom || undefined}
                onChange={(event) => filter(setDateTo)(event.target.value)}
              />
            </>
          }
        />
      </PageBody>

      {action?.kind === 'open' && <OpenCashSessionModal onClose={() => setAction(null)} />}
      {action?.kind === 'movement' && <CashMovementFormModal session={action.session} onClose={() => setAction(null)} />}
      {action?.kind === 'close' && <CloseCashSessionModal sessionId={action.session.id} onClose={() => setAction(null)} />}
      {action?.kind === 'detail' && (
        <CashSessionDetailModal
          sessionId={action.session.id}
          onClose={() => setAction(null)}
          onCloseSession={(session) => setAction({ kind: 'close', session })}
          onMovement={(session) => setAction({ kind: 'movement', session })}
        />
      )}
    </>
  )
}
