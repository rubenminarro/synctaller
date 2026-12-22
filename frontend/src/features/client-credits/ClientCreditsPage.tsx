import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { CLIENT_CREDIT_ORIGINS, CLIENT_CREDIT_STATE, clientCreditsApi, type ClientCredit } from '@/features/client-credits/api'
import { formatDate, formatGuarani } from '@/lib/format'
import { useListParams } from '@/lib/useListParams'

/**
 * Saldos a favor (COB-07 y COB-09): lo que el taller le debe a cada cliente, con su origen y lo disponible. Por
 * defecto, los disponibles, del más antiguo al más nuevo (regla 16).
 */
export function ClientCreditsPage() {
  const navigate = useNavigate()
  // Desde el estado de cuenta: los saldos de un cliente.
  const [searchParams, setSearchParams] = useSearchParams()
  const clientId = searchParams.get('client_id') ?? ''
  const list = useListParams()
  const [state, setState] = useState('available')
  const [origin, setOrigin] = useState('')
  const [minAge, setMinAge] = useState('')

  const params = { ...list.params, state, origin, min_age_days: minAge, client_id: clientId }
  const query = useQuery({
    queryKey: ['client-credits', 'list', params],
    queryFn: () => clientCreditsApi.list(params),
    placeholderData: keepPreviousData,
  })

  const filter = (set: (value: string) => void) => (event: React.ChangeEvent<HTMLSelectElement>) => {
    set(event.target.value)
    list.setPage(1)
  }

  const columns: Column<ClientCredit>[] = [
    {
      key: 'code',
      header: 'Saldo',
      render: (credit) => (
        <>
          <Link to={`/client-credits/${credit.id}`} onClick={(event) => event.stopPropagation()}>
            {credit.code}
          </Link>
          <div className="small text-secondary">{formatDate(credit.credit_date)}</div>
        </>
      ),
    },
    {
      key: 'client',
      header: 'Cliente',
      render: (credit) => (
        <>
          <div>{credit.client?.display_name}</div>
          <div className="small text-secondary">{credit.client?.document_number}</div>
        </>
      ),
    },
    { key: 'origin', header: 'Origen', render: (credit) => <CreditOrigin credit={credit} /> },
    { key: 'amount', header: 'Importe', className: 'text-end text-nowrap', render: (credit) => formatGuarani(credit.amount) },
    { key: 'available', header: 'Disponible', className: 'text-end text-nowrap fw-bold', render: (credit) => formatGuarani(credit.available) },
    {
      key: 'age',
      header: 'Antigüedad',
      className: 'text-end text-nowrap',
      render: (credit) => (credit.age_days === null ? <span className="text-secondary">—</span> : `${credit.age_days} día(s)`),
    },
    {
      key: 'state',
      header: 'Estado',
      render: (credit) => (
        <>
          <StatusBadge value={credit.state.value} map={CLIENT_CREDIT_STATE} />
          {credit.pending_approval && <div className="small text-warning">Baja en aprobación</div>}
        </>
      ),
    },
  ]

  return (
    <>
      <PageHeader pretitle="Caja" title="Saldos a favor" />
      <PageBody>
        <DataTable
          columns={columns}
          rows={query.data?.items}
          rowKey={(credit) => credit.id}
          isLoading={query.isFetching}
          error={query.error}
          onRetry={() => void query.refetch()}
          pagination={query.data?.pagination}
          onPageChange={list.setPage}
          emptyMessage="No hay saldos a favor con estos filtros."
          search={{ value: list.searchInput, onChange: list.setSearchInput, placeholder: 'Código, cliente o RUC…' }}
          onRowClick={(credit) => navigate(`/client-credits/${credit.id}`)}
          toolbar={
            <div className="d-flex flex-wrap gap-2">
              <select className="form-select form-select-sm w-auto" aria-label="Filtrar por estado" value={state} onChange={filter(setState)}>
                <option value="">Todos los estados</option>
                {Object.entries(CLIENT_CREDIT_STATE).map(([value, { label }]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
              </select>
              <select className="form-select form-select-sm w-auto" aria-label="Filtrar por origen" value={origin} onChange={filter(setOrigin)}>
                <option value="">Todos los orígenes</option>
                {Object.entries(CLIENT_CREDIT_ORIGINS).map(([value, label]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
              </select>
              <select className="form-select form-select-sm w-auto" aria-label="Filtrar por antigüedad" value={minAge} onChange={filter(setMinAge)}>
                <option value="">Cualquier antigüedad</option>
                <option value="30">Disponibles hace más de 30 días</option>
                <option value="60">Disponibles hace más de 60 días</option>
                <option value="90">Disponibles hace más de 90 días</option>
              </select>
              {clientId && (
                <button type="button" className="btn btn-sm btn-outline-secondary" onClick={() => setSearchParams({})}>
                  Solo un cliente · ver todos
                </button>
              )}
            </div>
          }
        />
        <div className="small text-secondary mt-2">
          Un saldo a favor nace de una nota de crédito que supera lo que falta cobrar de la factura, o del remanente de un
          lote de pago. Se aplica a otra factura del mismo cliente o se le devuelve el dinero; nunca se compensa solo.
        </div>
      </PageBody>
    </>
  )
}

/** El origen del saldo, con el enlace a su documento. */
export function CreditOrigin({ credit }: { credit: Pick<ClientCredit, 'origin' | 'origin_document'> }) {
  const document = credit.origin_document
  if (!document) return <>{credit.origin.label}</>

  return document.type === 'payment_batch' ? (
    <>
      <div>{credit.origin.label}</div>
      <Link className="small" to={`/payment-batches/${document.id}`} onClick={(event) => event.stopPropagation()}>
        Lote {document.number}
      </Link>
    </>
  ) : (
    <>
      <div>
        {credit.origin.label} {document.number}
      </div>
      {document.invoice_id && (
        <Link className="small" to={`/invoices/${document.invoice_id}`} onClick={(event) => event.stopPropagation()}>
          Factura {document.invoice_number}
        </Link>
      )}
    </>
  )
}
