import { useState } from 'react'
import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconPlus } from '@tabler/icons-react'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { PAYMENT_BATCH_STATUS, paymentBatchesApi, type PaymentBatch } from '@/features/payment-batches/api'
import { BatchSettlementBadge } from '@/features/payment-batches/PaymentBatchesPage'
import { formatDate, formatGuarani } from '@/lib/format'

/**
 * Lotes de pago de la aseguradora (ASE-02, regla 13): los de su cliente como pagador y "Registrar lote", que abre el
 * formulario con el pagador ya elegido.
 */
export function InsurerPaymentBatchesCard({ clientId }: { clientId: number }) {
  const { can } = useAuth()
  const [page, setPage] = useState(1)

  const params = { client_id: clientId, page, per_page: 5 }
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
          {can('payment-batches.show') ? <Link to={`/payment-batches/${batch.id}`}>{batch.code}</Link> : batch.code}
          <div className="small text-secondary">{formatDate(batch.batch_date)}</div>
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
    <DataTable
      title="Lotes de pago"
      columns={columns}
      rows={query.data?.items}
      rowKey={(batch) => batch.id}
      isLoading={query.isFetching}
      error={query.error}
      onRetry={() => void query.refetch()}
      pagination={query.data?.pagination}
      onPageChange={setPage}
      emptyMessage="La aseguradora todavía no tiene lotes de pago."
      toolbar={
        can('payment-batches.store') && (
          <Link to={`/payment-batches/new?client_id=${clientId}`} className="btn btn-primary btn-sm ms-auto">
            <IconPlus size={16} className="me-1" aria-hidden="true" />
            Registrar lote
          </Link>
        )
      }
    />
  )
}
