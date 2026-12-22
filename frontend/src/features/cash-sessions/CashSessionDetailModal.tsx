import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { IconBan } from '@tabler/icons-react'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'
import { IconButton } from '@/components/ui/IconButton'
import { Modal } from '@/components/ui/Modal'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { CASH_SESSION_STATUS, cashSessionsApi, type CashMovement, type CashSession, type CashSessionSummary } from '@/features/cash-sessions/api'
import { PendingApprovalNotice } from '@/features/operation-approvals/PendingApprovalNotice'
import { PAYMENT_STATUS } from '@/features/payments/api'
import { cancellationReasonText, type CancellationInput } from '@/lib/cancellation'
import { formatDateTime, formatGuarani } from '@/lib/format'
import { useApiMutation } from '@/lib/useApiMutation'

interface CashSessionDetailModalProps {
  sessionId: number
  onClose: () => void
  onCloseSession: (session: CashSession) => void
  onMovement: (session: CashSession) => void
}

/**
 * Detalle de una sesión (`cash-sessions.show`): el efectivo esperado y su desglose, lo registrado por medio de pago,
 * los cheques y los movimientos manuales. Todos los importes los calcula la API.
 */
export function CashSessionDetailModal({ sessionId, onClose, onCloseSession, onMovement }: CashSessionDetailModalProps) {
  const { can } = useAuth()
  const [cancelling, setCancelling] = useState<CashMovement | null>(null)
  const query = useQuery({ queryKey: ['cash-sessions', 'detail', sessionId], queryFn: () => cashSessionsApi.show(sessionId) })
  const movements = useQuery({ queryKey: ['cash-sessions', 'movements', sessionId], queryFn: () => cashSessionsApi.movements(sessionId) })
  const session = query.data
  const open = session?.status.value === 'open'

  const cancel = useApiMutation((input: CancellationInput) => cashSessionsApi.cancelMovement(cancelling?.id ?? 0, input), {
    invalidate: [['cash-sessions']],
    successMessage: 'Movimiento anulado.',
    onSuccess: () => setCancelling(null),
  })

  if (cancelling) {
    return (
      <ConfirmDialog
        open
        title="Anular movimiento"
        message={
          <>
            ¿Anular el {cancelling.type.label.toLowerCase()} de <strong>{formatGuarani(cancelling.amount)}</strong> ({cancelling.description})? Deja de
            contar en el efectivo esperado.
          </>
        }
        confirmLabel="Anular movimiento"
        variant="danger"
        reason={{ label: 'Motivo de la anulación', withCode: true }}
        isLoading={cancel.isPending}
        error={cancel.error}
        onConfirm={(reason, reasonCode) => cancel.mutate({ reason: reason ?? '', reason_code: reasonCode ?? null })}
        onClose={() => setCancelling(null)}
      />
    )
  }

  return (
    <Modal
      open
      size="lg"
      title={session ? `${session.cash_register?.name ?? 'Caja'} · ${formatDateTime(session.opened_at)}` : 'Sesión de caja'}
      onClose={onClose}
      footer={
        <>
          <button type="button" className="btn btn-link link-secondary me-auto" onClick={onClose}>
            Cerrar
          </button>
          {session && open && can('cash-movements.store') && (
            <button type="button" className="btn" onClick={() => onMovement(session)}>
              Movimiento
            </button>
          )}
          {session && open && can('cash-sessions.close') && (
            <button type="button" className="btn btn-outline-danger" onClick={() => onCloseSession(session)}>
              Cerrar caja
            </button>
          )}
        </>
      }
    >
      {session?.pending_approval && <PendingApprovalNotice pending={session.pending_approval} invalidate={[['cash-sessions'], ['cash-registers']]} />}
      {session ? (
        <>
          <SessionData session={session} />
          {session.summary && <SummaryData summary={session.summary} />}
          <h4 className="mt-4">Movimientos</h4>
          {movements.error && <ErrorState error={movements.error} onRetry={() => void movements.refetch()} />}
          {movements.data && movements.data.length === 0 && <p className="text-secondary">Sin movimientos.</p>}
          {movements.data && movements.data.length > 0 && (
            <div className="table-responsive">
              <table className="table table-sm table-vcenter">
                <thead>
                  <tr>
                    <th>Fecha</th>
                    <th>Tipo</th>
                    <th>Descripción</th>
                    <th className="text-end">Monto</th>
                    <th>Estado</th>
                    <th className="w-1">
                      <span className="visually-hidden">Acciones</span>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {movements.data.map((movement) => (
                    <tr key={movement.id}>
                      <td className="text-nowrap">
                        {formatDateTime(movement.created_at)}
                        <div className="small text-secondary">{movement.created_by?.name ?? '—'}</div>
                      </td>
                      <td>{movement.type.label}</td>
                      <td>
                        {movement.description}
                        {movement.status.value === 'cancelled' && (
                          <div className="small text-red">
                            Anulado: {cancellationReasonText(movement.cancellation_reason, movement.cancellation_reason_code)}
                          </div>
                        )}
                      </td>
                      <td className="text-end text-nowrap">{formatGuarani(movement.amount)}</td>
                      <td>
                        <StatusBadge value={movement.status.value} map={PAYMENT_STATUS} />
                      </td>
                      <td>
                        {open && movement.status.value === 'registered' && can('cash-movements.cancel') && (
                          <IconButton label={`Anular ${movement.description}`} icon={IconBan} variant="danger" onClick={() => setCancelling(movement)} />
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </>
      ) : query.error ? (
        <ErrorState error={query.error} onRetry={() => void query.refetch()} />
      ) : (
        <LoadingState />
      )}
    </Modal>
  )
}

function SessionData({ session }: { session: CashSession }) {
  return (
    <dl className="row">
      <dt className="col-5">Estado</dt>
      <dd className="col-7">
        <StatusBadge value={session.status.value} map={CASH_SESSION_STATUS} />
      </dd>
      <dt className="col-5">Apertura</dt>
      <dd className="col-7">
        {formatDateTime(session.opened_at)} · {session.opened_by?.name ?? '—'}
      </dd>
      <dt className="col-5">Fondo inicial</dt>
      <dd className="col-7">{formatGuarani(session.opening_amount)}</dd>
      {session.counted_cash !== null && (
        <>
          <dt className="col-5">Esperado al cerrar</dt>
          <dd className="col-7">{session.expected_cash !== null ? formatGuarani(session.expected_cash) : '—'}</dd>
          <dt className="col-5">Contado</dt>
          <dd className="col-7">{formatGuarani(session.counted_cash)}</dd>
          <dt className="col-5">Diferencia</dt>
          <dd className="col-7">{session.difference !== null ? <Difference value={session.difference} /> : '—'}</dd>
        </>
      )}
      {session.difference_reason && (
        <>
          <dt className="col-5">Justificación</dt>
          <dd className="col-7" style={{ whiteSpace: 'pre-line' }}>
            {session.difference_reason}
          </dd>
        </>
      )}
      {session.closed_at && (
        <>
          <dt className="col-5">Cierre</dt>
          <dd className="col-7">
            {formatDateTime(session.closed_at)} · {session.closed_by?.name ?? '—'}
          </dd>
        </>
      )}
    </dl>
  )
}

function SummaryData({ summary }: { summary: CashSessionSummary }) {
  const { breakdown } = summary
  const lines: [string, string, '+' | '-'][] = [
    ['Fondo inicial', breakdown.opening_amount, '+'],
    ['Cobros en efectivo', breakdown.payments, '+'],
    ['Cobros anulados', breakdown.payments_cancelled, '-'],
    ['Pagos a proveedores en efectivo', breakdown.supplier_payments, '-'],
    ['Pagos a proveedores anulados', breakdown.supplier_payments_cancelled, '+'],
    ['Devoluciones de saldos a favor', breakdown.client_refunds ?? '0', '-'],
    ['Devoluciones anuladas', breakdown.client_refunds_cancelled ?? '0', '+'],
    ['Ingresos', breakdown.income, '+'],
    ['Egresos', breakdown.expense, '-'],
    ['Retiros', breakdown.withdrawal, '-'],
  ]

  return (
    <>
      <h4 className="mt-3">Efectivo esperado</h4>
      <table className="table table-sm mb-2">
        <tbody>
          {lines.map(([label, amount, sign]) => (
            <tr key={label}>
              <td>{label}</td>
              <td className="text-end text-nowrap">
                {sign === '-' ? '− ' : '+ '}
                {formatGuarani(amount)}
              </td>
            </tr>
          ))}
          <tr className="fw-bold">
            <td>Esperado</td>
            <td className="text-end text-nowrap">{formatGuarani(summary.expected_cash)}</td>
          </tr>
        </tbody>
      </table>

      <MethodTable title="Cobros por medio de pago" rows={summary.payments_by_method} />
      <MethodTable title="Pagos a proveedores por medio de pago" rows={summary.supplier_payments_by_method} />
      {(summary.client_refunds_by_method?.length ?? 0) > 0 && (
        <MethodTable title="Devoluciones de saldos a favor por medio" rows={summary.client_refunds_by_method ?? []} />
      )}

      <h4 className="mt-3">Cheques recibidos</h4>
      {summary.checks.length === 0 ? (
        <p className="text-secondary">Sin cheques.</p>
      ) : (
        <div className="table-responsive">
          <table className="table table-sm">
            <thead>
              <tr>
                <th>Cheque</th>
                <th>Factura / cliente</th>
                <th className="text-end">Monto</th>
                <th>Estado</th>
              </tr>
            </thead>
            <tbody>
              {summary.checks.map((check) => (
                <tr key={check.id}>
                  <td>
                    {check.reference ?? '—'}
                    {check.bank && <div className="small text-secondary">{check.bank}</div>}
                  </td>
                  <td>
                    {check.invoice_number ?? '—'}
                    {check.customer_name && <div className="small text-secondary">{check.customer_name}</div>}
                  </td>
                  <td className="text-end text-nowrap">{formatGuarani(check.amount)}</td>
                  <td>
                    <StatusBadge value={check.status.value} map={PAYMENT_STATUS} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  )
}

function MethodTable({ title, rows }: { title: string; rows: CashSessionSummary['payments_by_method'] }) {
  return (
    <>
      <h4 className="mt-3">{title}</h4>
      {rows.length === 0 ? (
        <p className="text-secondary">Sin operaciones.</p>
      ) : (
        <div className="table-responsive">
          <table className="table table-sm">
            <thead>
              <tr>
                <th>Medio</th>
                <th className="text-end">Registrados</th>
                <th className="text-end">Anulados</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((row) => (
                <tr key={row.method}>
                  <td>{row.label}</td>
                  <td className="text-end text-nowrap">
                    {formatGuarani(row.total)} <span className="small text-secondary">({row.count})</span>
                  </td>
                  <td className="text-end text-nowrap">
                    {formatGuarani(row.cancelled_total)} <span className="small text-secondary">({row.cancelled_count})</span>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  )
}

/** Diferencia del arqueo: contado menos esperado, calculada por la API. Negativa, faltante; positiva, sobrante. */
export function Difference({ value }: { value: string }) {
  const amount = Number(value)
  if (amount === 0) return <span className="text-green">Sin diferencia</span>
  return (
    <span className={amount < 0 ? 'text-red' : 'text-orange'}>
      {amount < 0 ? 'Faltante' : 'Sobrante'} {formatGuarani(Math.abs(amount))}
    </span>
  )
}
