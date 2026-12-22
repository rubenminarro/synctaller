import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { advanceInvoicesApi, INVOICE_PAYMENT_STATUS, INVOICE_STATUS, type AdvanceInvoiceSummary } from '@/features/invoices/api'
import { formatDate, formatGuarani } from '@/lib/format'
import { useListParams } from '@/lib/useListParams'

/**
 * Facturas de anticipo (COB-08, regla 24): si ya se descontaron en la factura final, la antigüedad de las pendientes y
 * el estado de su OT. Se generan desde el detalle de la OT. Importes con IVA incluido.
 */
export function AdvanceInvoicesPage() {
  const { can } = useAuth()
  const navigate = useNavigate()
  const list = useListParams()
  const [status, setStatus] = useState('')
  const [deducted, setDeducted] = useState('')

  const params = { ...list.params, status, deducted }
  const query = useQuery({
    queryKey: ['advance-invoices', params],
    queryFn: () => advanceInvoicesApi.list(params),
    placeholderData: keepPreviousData,
  })

  const filter = (setter: (value: string) => void) => (value: string) => {
    setter(value)
    list.setPage(1)
  }

  const columns: Column<AdvanceInvoiceSummary>[] = [
    {
      key: 'number',
      header: 'Número',
      className: 'text-nowrap',
      render: (advance) => advance.number ?? <span className="text-secondary">Borrador #{advance.id}</span>,
    },
    { key: 'date', header: 'Emisión', className: 'text-nowrap', render: (advance) => formatDate(advance.issue_date) },
    {
      key: 'customer',
      header: 'Cliente',
      render: (advance) => (
        <>
          <div>{advance.customer_name}</div>
          <div className="small text-secondary">{[advance.customer_tax_id, advance.condition.label].filter(Boolean).join(' · ')}</div>
        </>
      ),
    },
    {
      key: 'work_order',
      header: 'OT',
      className: 'text-nowrap',
      render: (advance) =>
        advance.work_order && (
          <>
            {can('work-orders.show') ? (
              <Link to={`/work-orders/${advance.work_order.id}`} onClick={(event) => event.stopPropagation()}>
                {advance.work_order.code}
              </Link>
            ) : (
              advance.work_order.code
            )}
            <div className="small text-secondary">{advance.work_order.status.label}</div>
          </>
        ),
    },
    { key: 'total', header: 'Total', className: 'text-end text-nowrap', render: (advance) => formatGuarani(advance.total) },
    {
      key: 'balance',
      header: 'Saldo',
      className: 'text-end text-nowrap',
      render: (advance) => (advance.status.value === 'issued' ? formatGuarani(advance.balance) : '—'),
    },
    {
      key: 'deducted',
      header: 'Descuento',
      render: (advance) =>
        advance.deducted_in ? (
          <>
            <Link to={`/invoices/${advance.deducted_in.id}`} onClick={(event) => event.stopPropagation()}>
              {advance.deducted_in.number ?? `Borrador #${advance.deducted_in.id}`}
            </Link>
            <div className="small text-secondary">{formatGuarani(advance.deducted_in.amount)}</div>
          </>
        ) : advance.age_days !== null ? (
          <span className={advance.age_days > 30 ? 'text-warning' : 'text-secondary'}>
            Pendiente · {advance.age_days === 1 ? '1 día' : `${advance.age_days} días`}
          </span>
        ) : (
          <span className="text-secondary">—</span>
        ),
    },
    {
      key: 'status',
      header: 'Estado',
      render: (advance) => (
        <div className="d-flex flex-wrap gap-1">
          <StatusBadge value={advance.status.value} map={INVOICE_STATUS} />
          {advance.payment_status && <StatusBadge value={advance.payment_status} map={INVOICE_PAYMENT_STATUS} />}
        </div>
      ),
    },
  ]

  return (
    <>
      <PageHeader pretitle="Caja" title="Anticipos" />
      <PageBody>
        <DataTable
          columns={columns}
          rows={query.data?.items}
          rowKey={(advance) => advance.id}
          isLoading={query.isFetching}
          error={query.error}
          onRetry={() => void query.refetch()}
          pagination={query.data?.pagination}
          onPageChange={list.setPage}
          emptyMessage="No hay facturas de anticipo: se generan desde el detalle de una orden de trabajo."
          onRowClick={can('invoices.show') ? (advance) => navigate(`/invoices/${advance.id}`) : undefined}
          search={{ value: list.searchInput, onChange: list.setSearchInput, placeholder: 'Número, cliente, RUC/CI u OT…' }}
          toolbar={
            <>
              <select
                className="form-select form-select-sm w-auto"
                aria-label="Filtrar por estado"
                value={status}
                onChange={(event) => filter(setStatus)(event.target.value)}
              >
                <option value="">Todos los estados</option>
                {Object.entries(INVOICE_STATUS).map(([value, { label }]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
              </select>
              <select
                className="form-select form-select-sm w-auto"
                aria-label="Filtrar por descuento"
                value={deducted}
                onChange={(event) => filter(setDeducted)(event.target.value)}
              >
                <option value="">Descontados y pendientes</option>
                <option value="false">Pendientes de descontar</option>
                <option value="true">Descontados</option>
              </select>
            </>
          }
        />
        <div className="small text-secondary mt-2">
          Importes en guaraníes, con IVA incluido. La antigüedad se cuenta desde la emisión, mientras el anticipo no se descuente.
        </div>
      </PageBody>
    </>
  )
}
