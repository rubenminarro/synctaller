import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconCheck, IconPlus, IconX } from '@tabler/icons-react'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { IconButton } from '@/components/ui/IconButton'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { BATCH_INVALIDATE, PAYMENT_BATCH_STATUS, paymentBatchesApi, type PaymentBatch } from '@/features/payment-batches/api'
import { BatchSettlementModal } from '@/features/payment-batches/BatchSettlementModal'
import { PAYMENT_SETTLEMENT_STATUS } from '@/features/payment-settlements/api'
import { formatDate, formatGuarani } from '@/lib/format'
import { useApiMutation } from '@/lib/useApiMutation'
import { useListParams } from '@/lib/useListParams'

/**
 * Lotes de pago (CON-03): transferencias o cheques que pagan varias facturas de un mismo pagador.
 */
export function PaymentBatchesPage() {
  const { can } = useAuth()
  const navigate = useNavigate()
  const list = useListParams()
  const [status, setStatus] = useState('')

  const params = { ...list.params, status }
  const query = useQuery({
    queryKey: ['payment-batches', 'list', params],
    queryFn: () => paymentBatchesApi.list(params),
    placeholderData: keepPreviousData,
  })

  const columns: Column<PaymentBatch>[] = [
    {
      key: 'code',
      header: 'Lote',
      render: (batch) => (
        <>
          <Link to={`/payment-batches/${batch.id}`} onClick={(event) => event.stopPropagation()}>
            {batch.code}
          </Link>
          <div className="small text-secondary">{formatDate(batch.batch_date)}</div>
        </>
      ),
    },
    {
      key: 'client',
      header: 'Pagador',
      render: (batch) => (
        <>
          <div>{batch.client?.display_name}</div>
          <div className="small text-secondary">{batch.client?.document_number}</div>
        </>
      ),
    },
    {
      key: 'method',
      header: 'Medio',
      render: (batch) => (
        <>
          <div>{batch.method.label}</div>
          <div className="small text-secondary">{[batch.reference, batch.bank].filter(Boolean).join(' · ')}</div>
        </>
      ),
    },
    { key: 'invoices', header: 'Facturas', className: 'text-end', render: (batch) => batch.invoices_count },
    { key: 'amount', header: 'Importe', className: 'text-end text-nowrap', render: (batch) => formatGuarani(batch.transfer_amount) },
    { key: 'status', header: 'Estado', render: (batch) => <StatusBadge value={batch.status.value} map={PAYMENT_BATCH_STATUS} /> },
    { key: 'settlement', header: 'Acreditación', render: (batch) => <BatchSettlementBadge batch={batch} /> },
  ]

  return (
    <>
      <PageHeader
        pretitle="Caja"
        title="Lotes de pago"
        actions={
          can('payment-batches.store') && (
            <Link to="/payment-batches/new" className="btn btn-primary">
              <IconPlus size={18} className="me-1" aria-hidden="true" />
              Registrar lote
            </Link>
          )
        }
      />
      <PageBody>
        <DataTable
          columns={columns}
          rows={query.data?.items}
          rowKey={(batch) => batch.id}
          isLoading={query.isFetching}
          error={query.error}
          onRetry={() => void query.refetch()}
          pagination={query.data?.pagination}
          onPageChange={list.setPage}
          emptyMessage="No hay lotes de pago registrados."
          search={{ value: list.searchInput, onChange: list.setSearchInput, placeholder: 'Lote, referencia o pagador…' }}
          onRowClick={(batch) => navigate(`/payment-batches/${batch.id}`)}
          toolbar={
            <select
              className="form-select form-select-sm w-auto"
              aria-label="Filtrar por estado"
              value={status}
              onChange={(event) => {
                setStatus(event.target.value)
                list.setPage(1)
              }}
            >
              <option value="">Todos los estados</option>
              {Object.entries(PAYMENT_BATCH_STATUS).map(([value, { label }]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </select>
          }
        />
        <div className="small text-secondary mt-2">
          Un lote es una transferencia o un cheque que paga varias facturas de un mismo pagador, imputado entero. Cada línea
          es un cobro común; el lote se anula entero y se acredita una vez, desde Acreditaciones.
        </div>
      </PageBody>
    </>
  )
}

export function BatchSettlementBadge({ batch }: { batch: Pick<PaymentBatch, 'status' | 'settlement'> }) {
  if (!batch.settlement) {
    return batch.status.value === 'registered' ? <span className="badge bg-azure-lt">Pendiente</span> : <span className="text-secondary">—</span>
  }

  return (
    <>
      <StatusBadge value={batch.settlement.status.value} map={PAYMENT_SETTLEMENT_STATUS} />
      {batch.settlement.credited_on && (
        <div className="small text-secondary">
          {formatDate(batch.settlement.credited_on)}
          {batch.settlement.bank_account_name && ` · ${batch.settlement.bank_account_name}`}
        </div>
      )}
    </>
  )
}

/**
 * Lotes pendientes de acreditar, en la bandeja de acreditaciones (CON-03, regla 12): cada lote es una fila, con
 * "Confirmar" y "Rechazar". Sus cobros no figuran sueltos en la bandeja.
 */
export function PendingBatchesTable() {
  const { can } = useAuth()
  const [confirming, setConfirming] = useState<PaymentBatch | null>(null)
  const [rejecting, setRejecting] = useState<PaymentBatch | null>(null)
  const [page, setPage] = useState(1)

  const params = { page, per_page: 10, settlement_status: 'pending' }
  const query = useQuery({
    queryKey: ['payment-batches', 'pending', params],
    queryFn: () => paymentBatchesApi.list(params),
    placeholderData: keepPreviousData,
  })

  const reject = useApiMutation((reason: string) => paymentBatchesApi.rejectSettlement(rejecting!.id, reason), {
    invalidate: BATCH_INVALIDATE,
    successMessage: 'Rechazo registrado. El lote sigue registrado hasta que el administrador lo anule.',
    onSuccess: () => setRejecting(null),
  })

  // Sin lotes pendientes, la sección no se muestra.
  if (!query.data || query.data.items.length === 0) return null

  const columns: Column<PaymentBatch>[] = [
    {
      key: 'date',
      header: 'Fecha del lote',
      className: 'text-nowrap',
      render: (batch) => (
        <>
          <div>{formatDate(batch.batch_date)}</div>
          <div className="small text-secondary">{batch.pending_days === 0 ? 'hoy' : `hace ${batch.pending_days} día(s)`}</div>
        </>
      ),
    },
    {
      key: 'batch',
      header: 'Lote',
      render: (batch) => (
        <>
          <Link to={`/payment-batches/${batch.id}`}>{batch.code}</Link>
          <div className="small text-secondary">
            {batch.client?.display_name} · {batch.invoices_count} facturas
          </div>
        </>
      ),
    },
    {
      key: 'method',
      header: 'Medio',
      render: (batch) => (
        <>
          <div>{batch.method.label}</div>
          <div className="small text-secondary">{[batch.reference, batch.bank].filter(Boolean).join(' · ')}</div>
        </>
      ),
    },
    { key: 'amount', header: 'Importe', className: 'text-end text-nowrap', render: (batch) => formatGuarani(batch.transfer_amount) },
    {
      key: 'actions',
      header: <span className="visually-hidden">Acciones</span>,
      className: 'w-1 text-nowrap',
      render: (batch) => (
        <>
          {can('payment-settlements.confirm') && (
            <IconButton label={`Confirmar la acreditación del lote ${batch.code}`} icon={IconCheck} onClick={() => setConfirming(batch)} />
          )}
          {can('payment-settlements.reject') && (
            <IconButton label={`Rechazar: la transferencia del lote ${batch.code} no llegó`} icon={IconX} variant="danger" onClick={() => setRejecting(batch)} />
          )}
        </>
      ),
    },
  ]

  return (
    <div className="mb-3">
      <DataTable
        title="Lotes de pago pendientes"
        columns={columns}
        rows={query.data.items}
        rowKey={(batch) => batch.id}
        isLoading={query.isFetching}
        error={query.error}
        pagination={query.data.pagination}
        onPageChange={setPage}
      />
      {confirming && <BatchSettlementModal batch={confirming} onClose={() => setConfirming(null)} />}
      <ConfirmDialog
        open={rejecting !== null}
        title="Rechazar la acreditación del lote"
        message={
          rejecting && (
            <>
              La transferencia de <strong>{formatGuarani(rejecting.transfer_amount)}</strong> del lote {rejecting.code} no llegó.
              El lote sigue registrado y sus facturas siguen figurando cobradas hasta que el administrador lo anule; se le avisa.
            </>
          )
        }
        confirmLabel="Rechazar"
        variant="danger"
        reason={{ label: 'Motivo del rechazo' }}
        isLoading={reject.isPending}
        error={reject.error}
        onConfirm={(reason) => reject.mutate(reason ?? '')}
        onClose={() => setRejecting(null)}
      />
    </div>
  )
}
