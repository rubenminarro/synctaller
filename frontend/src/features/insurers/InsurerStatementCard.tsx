import { useState } from 'react'
import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { DataTable } from '@/components/ui/DataTable'
import { DownloadButton } from '@/components/ui/DownloadButton'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { useAuth } from '@/features/auth/useAuth'
import { defaultStatementPeriod, type StatementPeriod } from '@/features/clients/api'
import { insurersApi, type InsurerStatement, type StatementClaim } from '@/features/insurers/api'
import { formatDate, formatGuarani } from '@/lib/format'

type Movement = InsurerStatement['movements'][number]
type PendingInvoice = InsurerStatement['pending_invoices'][number]
type ClaimRow = InsurerStatement['by_claim'][number]

/** Debe o haber: vacío cuando es cero, para que se lea de qué lado está cada movimiento. */
function amount(value: string): string {
  return Number(value) === 0 ? '' : formatGuarani(value)
}

const AGING: { key: keyof InsurerStatement['summary']['aging']; label: string }[] = [
  { key: 'not_overdue', label: 'Al día' },
  { key: 'days_1_30', label: '1 a 30 días' },
  { key: 'days_31_60', label: '31 a 60 días' },
  { key: 'days_61_90', label: '61 a 90 días' },
  { key: 'days_over_90', label: 'Más de 90 días' },
]

/**
 * Estado de cuenta por aseguradora (ASE-01): el del cliente de la aseguradora, con el siniestro de cada factura, la
 * antigüedad de lo pendiente, el plazo de pago y el saldo por siniestro; descarga en CSV o PDF. Todo lo calcula la API.
 */
export function InsurerStatementCard({ insurerId }: { insurerId: number }) {
  const [period, setPeriod] = useState<StatementPeriod>(() => defaultStatementPeriod())

  const query = useQuery({
    queryKey: ['insurers', 'statement', insurerId, period],
    queryFn: () => insurersApi.statement(insurerId, period),
    placeholderData: keepPreviousData,
  })
  const faded = query.isFetching ? 'opacity-50' : ''

  return (
    <div className="d-flex flex-column gap-3">
      <div className="card">
        <div className="card-header flex-wrap gap-2">
          <h3 className="card-title me-auto">Estado de cuenta</h3>
          <input
            type="date"
            className="form-control form-control-sm w-auto"
            aria-label="Desde"
            title="Desde"
            value={period.date_from}
            max={period.date_to || undefined}
            onChange={(event) => setPeriod((current) => ({ ...current, date_from: event.target.value }))}
          />
          <input
            type="date"
            className="form-control form-control-sm w-auto"
            aria-label="Hasta"
            title="Hasta"
            value={period.date_to}
            min={period.date_from || undefined}
            onChange={(event) => setPeriod((current) => ({ ...current, date_to: event.target.value }))}
          />
          <DownloadButton label="CSV" className="btn btn-outline-secondary btn-sm" onDownload={() => insurersApi.downloadStatement(insurerId, 'csv', period)} />
          <DownloadButton label="PDF" className="btn btn-outline-secondary btn-sm" onDownload={() => insurersApi.downloadStatement(insurerId, 'pdf', period)} />
        </div>
        {query.data ? (
          <div className={faded}>
            <Summary statement={query.data} />
          </div>
        ) : query.error ? (
          <ErrorState error={query.error} onRetry={() => void query.refetch()} />
        ) : (
          <LoadingState />
        )}
      </div>
      {query.data && (
        <div className={`d-flex flex-column gap-3 ${faded}`}>
          <Tables statement={query.data} />
        </div>
      )}
    </div>
  )
}

function Summary({ statement }: { statement: InsurerStatement }) {
  const { summary } = statement

  return (
    <div className="card-body">
      <div className="row g-3">
        <div className="col-6 col-md-3">
          <div className="subheader">Saldo a hoy</div>
          <div className="h3 mb-0">{formatGuarani(summary.balance)}</div>
        </div>
        <div className="col-6 col-md-3">
          <div className="subheader">Vencido</div>
          <div className={`h3 mb-0 ${Number(summary.overdue) > 0 ? 'text-danger' : ''}`}>{formatGuarani(summary.overdue)}</div>
        </div>
        <div className="col-6 col-md-3">
          <div className="subheader">Facturas pendientes</div>
          <div className="h3 mb-0">{summary.pending_invoices_count}</div>
        </div>
        <div className="col-6 col-md-3">
          <div className="subheader">Máximo atraso</div>
          <div className="h3 mb-0">{summary.max_days_overdue} días</div>
          <div className="small text-secondary">
            Plazo de pago: {summary.payment_term_days === null ? '30 días (predeterminado)' : `${summary.payment_term_days} días`}
          </div>
        </div>
      </div>
      <div className="row g-2 mt-2">
        {AGING.map((bucket) => (
          <div key={bucket.key} className="col">
            <div className="small text-secondary">{bucket.label}</div>
            <div className={bucket.key !== 'not_overdue' && Number(summary.aging[bucket.key]) > 0 ? 'text-danger' : ''}>
              {formatGuarani(summary.aging[bucket.key])}
            </div>
          </div>
        ))}
      </div>
      {Number(summary.credit_available ?? 0) > 0 && (
        <div className="alert alert-info mt-3 mb-0 py-2" role="status">
          Tiene <strong>{formatGuarani(summary.credit_available ?? 0)}</strong> de saldo a favor disponible.
        </div>
      )}
      <p className="small text-secondary mt-3 mb-0">
        Importes en guaraníes, con IVA incluido. Los movimientos son del período elegido; el resumen, la antigüedad y las
        facturas pendientes, al {formatDate(statement.as_of)}. Sin fecha desde, toda la historia de la aseguradora.
      </p>
    </div>
  )
}

function Tables({ statement }: { statement: InsurerStatement }) {
  const { can } = useAuth()
  const invoiceLink = (id: number, number: string | null) =>
    number && can('invoices.show') ? <Link to={`/invoices/${id}`}>{number}</Link> : (number ?? '—')
  const claimCell = (claim: StatementClaim | null) => {
    if (!claim) return <span className="text-secondary">Sin siniestro</span>
    const label = claim.claim_number ?? claim.code

    return (
      <>
        <div>{can('claims.show') ? <Link to={`/claims/${claim.id}`}>{label}</Link> : label}</div>
        <div className="small text-secondary">{[claim.plate, claim.insured_name].filter(Boolean).join(' · ')}</div>
      </>
    )
  }

  return (
    <>
      <DataTable<Movement>
        title="Movimientos"
        rowKey={(row) => `${row.type}-${row.document_id}-${row.date}`}
        rows={statement.movements}
        emptyMessage="Sin movimientos en el período."
        toolbar={
          <span className="text-secondary small ms-auto">
            Saldo anterior: <strong>{formatGuarani(statement.opening_balance)}</strong> · Saldo final:{' '}
            <strong>{formatGuarani(statement.closing_balance)}</strong>
          </span>
        }
        columns={[
          { key: 'date', header: 'Fecha', render: (row) => formatDate(row.date) },
          { key: 'description', header: 'Descripción', render: (row) => row.description },
          { key: 'invoice', header: 'Factura', render: (row) => invoiceLink(row.invoice_id, row.invoice_number) },
          { key: 'claim', header: 'Siniestro', render: (row) => claimCell(row.claim) },
          { key: 'debit', header: 'Debe', className: 'text-end text-nowrap', render: (row) => amount(row.debit) },
          { key: 'credit', header: 'Haber', className: 'text-end text-nowrap', render: (row) => amount(row.credit) },
          { key: 'balance', header: 'Saldo', className: 'text-end text-nowrap', render: (row) => formatGuarani(row.balance) },
        ]}
      />

      <DataTable<PendingInvoice>
        title="Facturas pendientes"
        rowKey={(row) => row.invoice_id}
        rows={statement.pending_invoices}
        emptyMessage="La aseguradora no tiene facturas con saldo pendiente."
        columns={[
          { key: 'number', header: 'Factura', render: (row) => invoiceLink(row.invoice_id, row.number) },
          { key: 'claim', header: 'Siniestro', render: (row) => claimCell(row.claim) },
          { key: 'policy', header: 'Póliza', render: (row) => row.claim?.policy_number ?? '—' },
          { key: 'due_date', header: 'Vencimiento', render: (row) => formatDate(row.due_date) },
          {
            key: 'days_overdue',
            header: 'Atraso',
            className: 'text-end text-nowrap',
            render: (row) => (row.days_overdue > 0 ? <span className="text-danger">{row.days_overdue} días</span> : 'Al día'),
          },
          { key: 'total', header: 'Total', className: 'text-end text-nowrap', render: (row) => formatGuarani(row.total) },
          { key: 'balance', header: 'Saldo', className: 'text-end text-nowrap', render: (row) => formatGuarani(row.balance) },
        ]}
      />

      {statement.by_claim.length > 0 && (
        <DataTable<ClaimRow>
          title="Saldo por siniestro"
          rowKey={(row) => row.claim?.id ?? 0}
          rows={statement.by_claim}
          columns={[
            { key: 'claim', header: 'Siniestro', render: (row) => claimCell(row.claim) },
            { key: 'invoices_count', header: 'Facturas', className: 'text-end', render: (row) => row.invoices_count },
            { key: 'balance', header: 'Saldo', className: 'text-end text-nowrap', render: (row) => formatGuarani(row.balance) },
            {
              key: 'overdue',
              header: 'Vencido',
              className: 'text-end text-nowrap',
              render: (row) => <span className={Number(row.overdue) > 0 ? 'text-danger' : ''}>{formatGuarani(row.overdue)}</span>,
            },
            { key: 'max_days_overdue', header: 'Máximo atraso', className: 'text-end text-nowrap', render: (row) => `${row.max_days_overdue} días` },
          ]}
        />
      )}
    </>
  )
}
