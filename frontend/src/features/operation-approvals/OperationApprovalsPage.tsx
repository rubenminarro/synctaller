import { useState } from 'react'
import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import {
  OPERATION_APPROVAL_STATUS,
  SENSITIVE_OPERATIONS,
  operationApprovalsApi,
  type OperationApproval,
} from '@/features/operation-approvals/api'
import { cancellationReasonText } from '@/lib/cancellation'
import { formatDate, formatDateTime, formatGuarani } from '@/lib/format'
import { useApiMutation } from '@/lib/useApiMutation'
import { useListParams } from '@/lib/useListParams'

/** «La factura …» en medio de una frase: «la factura …». */
function inSentence(label: string | undefined): string {
  return label ? label.charAt(0).toLowerCase() + label.slice(1) : ''
}

/** Operaciones disponibles hoy (las de la Fase 2 todavía no generan solicitudes). */
const FILTERABLE_OPERATIONS = ['invoice_cancel', 'payment_cancel', 'credit_note_cancel', 'withholding_cancel', 'cash_session_difference'] as const

/**
 * Bandeja de solicitudes de anulación pendientes de aprobación (SEG-04). Aprobar ejecuta la anulación con el motivo
 * que cargó el solicitante; rechazar pide una nota. Nadie decide su propia solicitud: el backend lo rechaza y la
 * pantalla no ofrece las acciones.
 */
export function OperationApprovalsPage() {
  const { user } = useAuth()
  const list = useListParams()
  const [status, setStatus] = useState('pending')
  const [operation, setOperation] = useState('')
  const [deciding, setDeciding] = useState<{ approval: OperationApproval; action: 'approve' | 'reject' } | null>(null)

  const params = { page: list.params.page, per_page: list.params.per_page, status, operation }
  const query = useQuery({
    queryKey: ['operation-approvals', params],
    queryFn: () => operationApprovalsApi.list(params),
    placeholderData: keepPreviousData,
  })

  const done = {
    invalidate: [['operation-approvals'], ['invoices'], ['payments'], ['work-orders'], ['cash-sessions'], ['cash-registers']],
    onSuccess: () => setDeciding(null),
  }
  // El cierre de caja con diferencia (COB-04) no es una anulación: sus textos cambian.
  const closing = deciding?.approval.operation.value === 'cash_session_difference'
  const approve = useApiMutation((id: number) => operationApprovalsApi.approve(id), {
    ...done,
    successMessage: 'Solicitud aprobada: la operación se ejecutó.',
  })
  const reject = useApiMutation(({ id, notes }: { id: number; notes: string }) => operationApprovalsApi.reject(id, notes), {
    ...done,
    successMessage: 'Solicitud rechazada.',
  })

  const filter = (setter: (value: string) => void) => (value: string) => {
    setter(value)
    list.setPage(1)
  }

  const columns: Column<OperationApproval>[] = [
    {
      key: 'requested',
      header: 'Pedida',
      className: 'text-nowrap',
      render: (approval) => (
        <>
          <div>{formatDateTime(approval.requested_at)}</div>
          <div className="small text-secondary">{approval.requested_by?.name ?? '—'}</div>
        </>
      ),
    },
    {
      key: 'document',
      header: 'Operación',
      render: (approval) => (
        <>
          <div className="fw-medium">{approval.operation.label}</div>
          <div className="small">
            {approval.document.invoice_id ? (
              <Link to={`/invoices/${approval.document.invoice_id}`}>{approval.document.label}</Link>
            ) : (
              approval.document.label
            )}
          </div>
          {approval.document.customer_name && <div className="small text-secondary">{approval.document.customer_name}</div>}
        </>
      ),
    },
    {
      key: 'amount',
      header: 'Monto',
      className: 'text-end text-nowrap',
      render: (approval) => (
        <>
          <div>{formatGuarani(approval.amount)}</div>
          {approval.document_date && <div className="small text-secondary">{formatDate(approval.document_date)}</div>}
        </>
      ),
    },
    {
      key: 'reason',
      header: 'Motivo',
      render: (approval) => (
        <>
          <div className="small">{cancellationReasonText(approval.reason, approval.reason_code)}</div>
          {approval.decided_by && (
            <div className="small text-secondary">
              {approval.status.label} por {approval.decided_by.name} el {formatDateTime(approval.decided_at)}
              {approval.decision_notes && `: ${approval.decision_notes}`}
            </div>
          )}
        </>
      ),
    },
    {
      key: 'status',
      header: 'Estado',
      render: (approval) => <StatusBadge value={approval.status.value} map={OPERATION_APPROVAL_STATUS} />,
    },
    {
      key: 'actions',
      header: <span className="visually-hidden">Acciones</span>,
      className: 'text-end text-nowrap',
      render: (approval) => {
        if (approval.status.value !== 'pending') return null
        if (approval.requested_by?.id === user?.id) return <span className="small text-secondary">La decide otro usuario</span>
        return (
          <>
            <button type="button" className="btn btn-sm btn-success me-1" onClick={() => setDeciding({ approval, action: 'approve' })}>
              Aprobar
            </button>
            <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setDeciding({ approval, action: 'reject' })}>
              Rechazar
            </button>
          </>
        )
      },
    },
  ]

  return (
    <>
      <PageHeader pretitle="Caja" title="Aprobaciones" />
      <PageBody>
        <DataTable
          columns={columns}
          rows={query.data?.items}
          rowKey={(approval) => approval.id}
          isLoading={query.isFetching}
          error={query.error}
          onRetry={() => void query.refetch()}
          pagination={query.data?.pagination}
          onPageChange={list.setPage}
          emptyMessage={status === 'pending' ? 'No hay solicitudes pendientes de aprobación.' : 'No hay solicitudes.'}
          toolbar={
            <>
              <select
                className="form-select form-select-sm w-auto"
                aria-label="Filtrar por estado"
                value={status}
                onChange={(event) => filter(setStatus)(event.target.value)}
              >
                {Object.entries(OPERATION_APPROVAL_STATUS).map(([value, { label }]) => (
                  <option key={value} value={value}>
                    {label === 'Pendiente' ? 'Pendientes' : label}
                  </option>
                ))}
                <option value="all">Todas</option>
              </select>
              <select
                className="form-select form-select-sm w-auto"
                aria-label="Filtrar por operación"
                value={operation}
                onChange={(event) => filter(setOperation)(event.target.value)}
              >
                <option value="">Todas las operaciones</option>
                {FILTERABLE_OPERATIONS.map((value) => (
                  <option key={value} value={value}>
                    {SENSITIVE_OPERATIONS[value]}
                  </option>
                ))}
              </select>
            </>
          }
        />
      </PageBody>

      <ConfirmDialog
        open={deciding?.action === 'approve'}
        title={closing ? 'Aprobar el cierre con diferencia' : 'Aprobar la anulación'}
        message={
          <>
            ¿{closing ? 'Cerrar' : 'Anular'} {inSentence(deciding?.approval.document.label)}? Lo pidió {deciding?.approval.requested_by?.name ?? 'otro usuario'} con el
            motivo «{deciding && cancellationReasonText(deciding.approval.reason, deciding.approval.reason_code)}».
          </>
        }
        confirmLabel={closing ? 'Aprobar y cerrar' : 'Aprobar y anular'}
        variant="danger"
        isLoading={approve.isPending}
        error={approve.error}
        onConfirm={() => deciding && approve.mutate(deciding.approval.id)}
        onClose={() => setDeciding(null)}
      />
      <ConfirmDialog
        open={deciding?.action === 'reject'}
        title={closing ? 'Rechazar el cierre con diferencia' : 'Rechazar la anulación'}
        message={
          <>
            {closing
              ? `¿Rechazar el cierre de ${inSentence(deciding?.approval.document.label)}? La caja vuelve a quedar abierta y se cuenta de nuevo.`
              : `¿Rechazar la solicitud para anular ${inSentence(deciding?.approval.document.label)}? El documento sigue vigente.`}
          </>
        }
        confirmLabel="Rechazar"
        variant="warning"
        reason={{ label: 'Por qué se rechaza', field: 'notes' }}
        isLoading={reject.isPending}
        error={reject.error}
        onConfirm={(notes) => deciding && reject.mutate({ id: deciding.approval.id, notes: notes ?? '' })}
        onClose={() => setDeciding(null)}
      />
    </>
  )
}
