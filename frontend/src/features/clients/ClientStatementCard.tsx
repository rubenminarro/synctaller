import { useState } from 'react'
import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { DataTable } from '@/components/ui/DataTable'
import { DownloadButton } from '@/components/ui/DownloadButton'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { useAuth } from '@/features/auth/useAuth'
import {
  clientsApi,
  defaultStatementPeriod,
  type ClientStatement,
  type StatementMovement,
  type StatementPendingInvoice,
  type StatementPeriod,
} from '@/features/clients/api'
import { formatDate, formatGuarani } from '@/lib/format'

/** Debe o haber: vacío cuando es cero, para que se lea de qué lado está cada movimiento. */
function amount(value: string): string {
  return Number(value) === 0 ? '' : formatGuarani(value)
}

/**
 * Estado de cuenta del cliente (COB-05): período y resumen a hoy en una tarjeta, y debajo los movimientos del período
 * con su saldo y las facturas pendientes; descarga en CSV o PDF. Todos los importes los calcula la API.
 */
export function ClientStatementCard({ clientId }: { clientId: number }) {
  const [period, setPeriod] = useState<StatementPeriod>(() => defaultStatementPeriod())

  const query = useQuery({
    queryKey: ['clients', 'statement', clientId, period],
    queryFn: () => clientsApi.statement(clientId, period),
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
          <DownloadButton
            label="CSV"
            className="btn btn-outline-secondary btn-sm"
            onDownload={() => clientsApi.downloadStatement(clientId, 'csv', period)}
          />
          <DownloadButton
            label="PDF"
            className="btn btn-outline-secondary btn-sm"
            onDownload={() => clientsApi.downloadStatement(clientId, 'pdf', period)}
          />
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

/** COB-07: el saldo a favor disponible del cliente, aparte de lo que debe: se aplica o se devuelve, no se compensa solo. */
function CreditAvailable({ statement }: { statement: ClientStatement }) {
  const { can } = useAuth()

  return (
    <div className="alert alert-info mt-3 mb-0 py-2" role="status">
      Tiene <strong>{formatGuarani(statement.summary.credit_available ?? 0)}</strong> de saldo a favor disponible.{' '}
      {can('client-credits.index') && <Link to={`/client-credits?client_id=${statement.client.id}`}>Ver los saldos a favor</Link>}
    </div>
  )
}

function Summary({ statement }: { statement: ClientStatement }) {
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
          {summary.oldest_due_date && (
            <div className="small text-secondary">
              {summary.max_days_overdue > 0 ? 'Venció' : 'Vence'} el {formatDate(summary.oldest_due_date)}
            </div>
          )}
        </div>
      </div>
      {Number(summary.credit_available ?? 0) > 0 && <CreditAvailable statement={statement} />}
      <p className="small text-secondary mt-3 mb-0">
        Importes en guaraníes, con IVA incluido. Los movimientos son del período elegido; el resumen y las facturas
        pendientes, al {formatDate(statement.as_of)}. Sin fecha desde, toda la historia del cliente.
      </p>
    </div>
  )
}

function Tables({ statement }: { statement: ClientStatement }) {
  const { can } = useAuth()
  const invoiceLink = (id: number, number: string | null) =>
    number && can('invoices.show') ? <Link to={`/invoices/${id}`}>{number}</Link> : (number ?? '—')

  return (
    <>
      <DataTable<StatementMovement>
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
          { key: 'debit', header: 'Debe', className: 'text-end text-nowrap', render: (row) => amount(row.debit) },
          { key: 'credit', header: 'Haber', className: 'text-end text-nowrap', render: (row) => amount(row.credit) },
          { key: 'balance', header: 'Saldo', className: 'text-end text-nowrap', render: (row) => formatGuarani(row.balance) },
        ]}
      />

      <DataTable<StatementPendingInvoice>
        title="Facturas pendientes"
        rowKey={(row) => row.invoice_id}
        rows={statement.pending_invoices}
        emptyMessage="El cliente no tiene facturas con saldo pendiente."
        columns={[
          { key: 'number', header: 'Factura', render: (row) => invoiceLink(row.invoice_id, row.number) },
          { key: 'issue_date', header: 'Emisión', render: (row) => formatDate(row.issue_date) },
          { key: 'condition', header: 'Condición', render: (row) => row.condition },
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
    </>
  )
}
