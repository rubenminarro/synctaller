import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { DataTable } from '@/components/ui/DataTable'
import { useAuth } from '@/features/auth/useAuth'
import { bankAccountsApi } from '@/features/bank-accounts/api'
import { cardProcessorsApi } from '@/features/card-processors/api'
import {
  reportsApi,
  type ReportParams,
  type SettlementsDifferencesReport,
  type SettlementsFeesReport,
  type SettlementsPendingReport,
  type SettlementView,
} from '@/features/reports/api'
import { ReportView, StatTile } from '@/features/reports/ReportParts'
import type { ReportViewProps } from '@/features/reports/ReportsPage'
import { formatDate, formatGuarani } from '@/lib/format'

const VIEWS: { value: SettlementView; label: string }[] = [
  { value: 'pending', label: 'Pendientes' },
  { value: 'fees', label: 'Comisiones y gastos' },
  { value: 'differences', label: 'Diferencias' },
]

/**
 * Reportes de la acreditación de los cobros (CON-05): pendientes a hoy, comisiones y gastos del período y diferencias
 * del período. Todo lo calcula el backend; la pantalla solo muestra y filtra.
 */
export function SettlementsReportView({ params, filters, setFilters }: ReportViewProps) {
  const { can } = useAuth()

  const accounts = useQuery({
    queryKey: ['bank-accounts', 'report-filter'],
    queryFn: () => bankAccountsApi.list({ per_page: 100 }),
    enabled: can('bank-accounts.index'),
  })
  const processors = useQuery({
    queryKey: ['card-processors', 'report-filter'],
    queryFn: () => cardProcessorsApi.list({ per_page: 100 }),
    enabled: filters.settlement_view === 'fees' && can('card-processors.index'),
  })

  return (
    <>
      <div className="d-flex flex-wrap gap-2 mb-3">
        <div className="btn-group" role="group" aria-label="Reporte de acreditaciones">
          {VIEWS.map((option) => (
            <button
              key={option.value}
              type="button"
              className={`btn ${filters.settlement_view === option.value ? 'btn-primary' : 'btn-outline-primary'}`}
              aria-pressed={filters.settlement_view === option.value}
              onClick={() => setFilters({ settlement_view: option.value })}
            >
              {option.label}
            </button>
          ))}
        </div>
        {can('bank-accounts.index') && (
          <select
            className="form-select w-auto"
            aria-label="Cuenta"
            value={filters.bank_account_id}
            onChange={(event) => setFilters({ bank_account_id: event.target.value })}
          >
            <option value="">Todas las cuentas</option>
            {(accounts.data?.items ?? []).map((account) => (
              <option key={account.id} value={account.id}>
                {account.name}
              </option>
            ))}
          </select>
        )}
        {filters.settlement_view === 'pending' && (
          <select
            className="form-select w-auto"
            aria-label="Medio"
            value={filters.method}
            onChange={(event) => setFilters({ method: event.target.value as typeof filters.method })}
          >
            <option value="">Todos los medios</option>
            <option value="transfer">Transferencia</option>
            <option value="check">Cheque</option>
            <option value="card">Tarjeta</option>
          </select>
        )}
        {filters.settlement_view === 'fees' && can('card-processors.index') && (
          <select
            className="form-select w-auto"
            aria-label="Procesadora"
            value={filters.card_processor_id}
            onChange={(event) => setFilters({ card_processor_id: event.target.value })}
          >
            <option value="">Todas las procesadoras</option>
            {(processors.data?.items ?? []).map((processor) => (
              <option key={processor.id} value={processor.id}>
                {processor.name}
              </option>
            ))}
          </select>
        )}
        {filters.settlement_view === 'differences' && (
          <select
            className="form-select w-auto"
            aria-label="Signo"
            value={filters.sign}
            onChange={(event) => setFilters({ sign: event.target.value as typeof filters.sign })}
          >
            <option value="">De más y de menos</option>
            <option value="positive">Llegó de más</option>
            <option value="negative">Llegó de menos</option>
          </select>
        )}
      </div>
      {filters.settlement_view === 'pending' && <PendingView params={params} />}
      {filters.settlement_view === 'fees' && <FeesView params={params} />}
      {filters.settlement_view === 'differences' && <DifferencesView params={params} />}
    </>
  )
}

/** Enlace si el usuario puede abrir el destino; si no, solo el texto. */
function MaybeLink({ to, permission, children }: { to: string; permission: string; children: ReactNode }) {
  const { can } = useAuth()
  return can(permission) ? <Link to={to}>{children}</Link> : <>{children}</>
}

function PendingView({ params }: { params: ReportParams }) {
  const query = useQuery({
    queryKey: ['reports', 'settlements', 'pending', params],
    queryFn: () => reportsApi.settlementsPending(params),
    placeholderData: keepPreviousData,
  })

  return <ReportView query={query}>{(report) => <Pending report={report} />}</ReportView>
}

function Pending({ report }: { report: SettlementsPendingReport }) {
  const { totals } = report

  return (
    <>
      <p className="text-secondary">
        Al {formatDate(report.as_of)} · cobros por transferencia, cheque o tarjeta que todavía no se acreditaron, lo que
        espera aprobación, los rechazos sin anular, lo acreditado que falta conciliar y el dinero del extracto que el
        sistema no tiene. El efectivo va a la caja y no figura.
      </p>
      <div className="row row-cards mb-3">
        <StatTile label="Sin acreditar" value={formatGuarani(totals.unsettled_amount)} hint={`${totals.unsettled_count} cobro(s) o lote(s)`} />
        <StatTile label="En aprobación" value={formatGuarani(totals.awaiting_approval_amount)} hint={`${totals.awaiting_approval_count} acreditación(es)`} />
        <StatTile label="Rechazadas a anular" value={formatGuarani(totals.rejected_amount)} hint={`${totals.rejected_count} cobro(s) o lote(s)`} />
        <StatTile label="Sin conciliar" value={formatGuarani(totals.unreconciled_amount)} hint={`${totals.unreconciled_count} movimiento(s)`} />
        <StatTile
          label="Partidas sin registro"
          value={formatGuarani(totals.unregistered_amount)}
          hint={`${totals.unregistered_count} partida(s) del extracto`}
        />
      </div>
      <div className="row row-cards mb-3">
        {report.unsettled_by_age.map((bucket) => (
          <StatTile key={bucket.age} label={bucket.age_label} value={formatGuarani(bucket.amount)} hint={`${bucket.count} sin acreditar`} />
        ))}
      </div>
      <div className="mb-3">
        <DataTable
          title="Sin acreditar"
          rows={report.unsettled}
          rowKey={(row) => `${row.type}:${row.id}`}
          emptyMessage="No hay cobros sin acreditar."
          columns={[
            {
              key: 'code',
              header: 'Cobro o lote',
              render: (row) =>
                row.type === 'payment_batch' ? (
                  <MaybeLink to={`/payment-batches/${row.id}`} permission="payment-batches.show">
                    {row.code}
                  </MaybeLink>
                ) : row.invoice_id !== null ? (
                  <MaybeLink to={`/invoices/${row.invoice_id}`} permission="invoices.show">
                    {row.code ?? row.invoice_number ?? `#${row.id}`}
                  </MaybeLink>
                ) : (
                  (row.code ?? `#${row.id}`)
                ),
            },
            { key: 'method', header: 'Medio', render: (row) => row.method_label },
            {
              key: 'payer',
              header: 'Pagador',
              render: (row) => (
                <>
                  <div>{row.payer ?? '—'}</div>
                  <div className="small text-secondary">
                    {row.type === 'payment_batch' ? `${row.invoices_count} facturas` : (row.invoice_number ?? '')}
                  </div>
                </>
              ),
            },
            { key: 'date', header: 'Fecha', render: (row) => formatDate(row.date) },
            { key: 'days', header: 'Días', className: 'text-end', render: (row) => row.pending_days },
            { key: 'amount', header: 'Importe', className: 'text-end', render: (row) => formatGuarani(row.amount) },
          ]}
        />
      </div>
      <div className="mb-3">
        <DataTable
          title="En aprobación"
          rows={report.awaiting_approval}
          rowKey={(row) => `${row.type}:${row.id}`}
          emptyMessage="No hay acreditaciones esperando aprobación."
          columns={[
            {
              key: 'code',
              header: 'Acreditación',
              render: (row) => (
                <MaybeLink to="/operation-approvals" permission="operation-approvals.index">
                  {row.type_label} {row.code ?? ''}
                </MaybeLink>
              ),
            },
            { key: 'payer', header: 'Pagador o procesadora', render: (row) => row.payer ?? '—' },
            { key: 'account', header: 'Cuenta', render: (row) => row.bank_account_name ?? '—' },
            { key: 'credited_on', header: 'Acreditación', render: (row) => formatDate(row.credited_on) },
            { key: 'requested_by', header: 'Pedida por', render: (row) => row.requested_by ?? '—' },
            { key: 'credited', header: 'Acreditado', className: 'text-end', render: (row) => formatGuarani(row.credited_amount) },
            { key: 'difference', header: 'Diferencia', className: 'text-end', render: (row) => formatGuarani(row.difference_amount) },
          ]}
        />
      </div>
      <div className="mb-3">
        <DataTable
          title="Rechazadas a anular"
          rows={report.rejected}
          rowKey={(row) => `${row.type}:${row.id}`}
          emptyMessage="No hay rechazos pendientes de anular."
          columns={[
            {
              key: 'code',
              header: 'Cobro o lote',
              render: (row) =>
                row.payment_batch_id !== null ? (
                  <MaybeLink to={`/payment-batches/${row.payment_batch_id}`} permission="payment-batches.show">
                    {row.code}
                  </MaybeLink>
                ) : (
                  <MaybeLink to="/payment-settlements" permission="payment-settlements.index">
                    {row.type_label} {row.code ?? ''}
                  </MaybeLink>
                ),
            },
            { key: 'payer', header: 'Pagador', render: (row) => row.payer ?? '—' },
            {
              key: 'reason',
              header: 'Motivo',
              render: (row) => (
                <>
                  <div>{row.rejection_reason ?? '—'}</div>
                  <div className="small text-secondary">
                    {formatDate(row.rejected_on)} · {row.rejected_by ?? '—'}
                  </div>
                </>
              ),
            },
            { key: 'days', header: 'Días', className: 'text-end', render: (row) => row.days_since_rejection },
            { key: 'amount', header: 'Importe', className: 'text-end', render: (row) => formatGuarani(row.amount) },
          ]}
        />
      </div>
      <div className="mb-3">
        <DataTable
          title="Sin conciliar por cuenta"
          rows={report.unreconciled_by_account}
          rowKey={(row) => row.bank_account_id}
          emptyMessage="Todo lo acreditado está conciliado."
          columns={[
            {
              key: 'account',
              header: 'Cuenta',
              render: (row) => (
                <MaybeLink to="/bank-reconciliations" permission="bank-reconciliations.index">
                  {row.bank_account_name}
                </MaybeLink>
              ),
            },
            { key: 'count', header: 'Movimientos', className: 'text-end', render: (row) => row.count },
            { key: 'oldest', header: 'Más antiguo', render: (row) => formatDate(row.oldest_credited_on) },
            {
              key: 'last',
              header: 'Conciliada hasta',
              render: (row) => (row.last_reconciled_until ? formatDate(row.last_reconciled_until) : 'Nunca'),
            },
            { key: 'amount', header: 'Importe', className: 'text-end', render: (row) => formatGuarani(row.amount) },
          ]}
        />
      </div>
      <div className="mb-3">
        <DataTable
          title="Acreditado sin conciliar"
          rows={report.unreconciled}
          rowKey={(row) => `${row.type}:${row.id}`}
          emptyMessage="Todo lo acreditado está conciliado."
          columns={[
            { key: 'type', header: 'Tipo', render: (row) => `${row.type_label} ${row.code ?? ''}` },
            { key: 'payer', header: 'Pagador o procesadora', render: (row) => row.payer ?? '—' },
            { key: 'account', header: 'Cuenta', render: (row) => row.bank_account_name },
            { key: 'credited_on', header: 'Acreditación', render: (row) => formatDate(row.credited_on) },
            { key: 'days', header: 'Días', className: 'text-end', render: (row) => row.days_unreconciled },
            { key: 'amount', header: 'Importe', className: 'text-end', render: (row) => formatGuarani(row.amount) },
          ]}
        />
      </div>
      <DataTable
        title="Partidas del extracto sin registro"
        rows={report.unregistered_lines}
        rowKey={(row) => row.id}
        emptyMessage="No hay partidas del extracto sin registro."
        columns={[
          { key: 'date', header: 'Fecha en el extracto', render: (row) => formatDate(row.statement_date) },
          { key: 'description', header: 'Descripción', render: (row) => row.description },
          {
            key: 'reconciliation',
            header: 'Conciliación',
            render: (row) => (
              <MaybeLink to={`/bank-reconciliations/${row.bank_reconciliation_id}`} permission="bank-reconciliations.index">
                {row.bank_account_name ?? '—'} · {row.reconciliation_status_label}
              </MaybeLink>
            ),
          },
          { key: 'amount', header: 'Importe', className: 'text-end', render: (row) => formatGuarani(row.amount) },
        ]}
      />
    </>
  )
}

function FeesView({ params }: { params: ReportParams }) {
  const query = useQuery({
    queryKey: ['reports', 'settlements', 'fees', params],
    queryFn: () => reportsApi.settlementsFees(params),
    placeholderData: keepPreviousData,
  })

  return <ReportView query={query}>{(report) => <Fees report={report} />}</ReportView>
}

function Fees({ report }: { report: SettlementsFeesReport }) {
  const { totals } = report

  return (
    <>
      <p className="text-secondary">
        Liquidaciones de tarjeta registradas, por la fecha de la factura-liquidación, y gastos bancarios de las
        acreditaciones, por la fecha de acreditación. Las retenciones van aparte de la comisión: son un crédito tributario.
      </p>
      <div className="row row-cards mb-3">
        <StatTile label="Comisiones" value={formatGuarani(totals.commission_amount)} hint={`${totals.card_settlements_count} liquidación(es), IVA incluido`} />
        <StatTile label="IVA de las comisiones" value={formatGuarani(totals.commission_vat_amount)} />
        <StatTile label="Retención de IVA" value={formatGuarani(totals.vat_withholding_amount)} />
        <StatTile label="Retención de IRE" value={formatGuarani(totals.income_withholding_amount)} />
        <StatTile label="Gastos bancarios" value={formatGuarani(totals.bank_charges)} hint={`${totals.bank_charges_count} acreditación(es)`} />
      </div>
      <div className="mb-3">
        <DataTable
          title="Por procesadora"
          rows={report.by_processor}
          rowKey={(row) => row.processor_name}
          emptyMessage="No hay liquidaciones de tarjeta en el período."
          columns={[
            { key: 'processor', header: 'Procesadora', render: (row) => row.processor_name },
            { key: 'count', header: 'Liquidaciones', className: 'text-end', render: (row) => row.card_settlements_count },
            { key: 'gross', header: 'Bruto', className: 'text-end', render: (row) => formatGuarani(row.gross_amount) },
            { key: 'commission', header: 'Comisión', className: 'text-end', render: (row) => formatGuarani(row.commission_amount) },
            { key: 'vat', header: 'IVA comisión', className: 'text-end', render: (row) => formatGuarani(row.commission_vat_amount) },
            { key: 'vat_wh', header: 'Ret. IVA', className: 'text-end', render: (row) => formatGuarani(row.vat_withholding_amount) },
            { key: 'income_wh', header: 'Ret. IRE', className: 'text-end', render: (row) => formatGuarani(row.income_withholding_amount) },
            { key: 'net', header: 'Neto esperado', className: 'text-end', render: (row) => formatGuarani(row.expected_net_amount) },
            { key: 'credited', header: 'Acreditado', className: 'text-end', render: (row) => formatGuarani(row.credited_amount) },
          ]}
        />
      </div>
      <div className="mb-3">
        <DataTable
          title="Liquidaciones de tarjeta"
          rows={report.card_settlements}
          rowKey={(row) => row.card_settlement_id}
          emptyMessage="No hay liquidaciones de tarjeta en el período."
          columns={[
            {
              key: 'document',
              header: 'Factura-liquidación',
              render: (row) => (
                <>
                  <div>{row.document_number}</div>
                  <div className="small text-secondary">
                    {row.processor_name ?? '—'} · timbrado {row.stamp_number}
                  </div>
                </>
              ),
            },
            { key: 'date', header: 'Fecha', render: (row) => formatDate(row.document_date) },
            { key: 'credited_on', header: 'Acreditación', render: (row) => formatDate(row.credited_on) },
            { key: 'count', header: 'Cobros', className: 'text-end', render: (row) => row.payments_count },
            { key: 'gross', header: 'Bruto', className: 'text-end', render: (row) => formatGuarani(row.gross_amount) },
            { key: 'commission', header: 'Comisión', className: 'text-end', render: (row) => formatGuarani(row.commission_amount) },
            { key: 'vat', header: 'IVA comisión', className: 'text-end', render: (row) => formatGuarani(row.commission_vat_amount) },
            { key: 'vat_wh', header: 'Ret. IVA', className: 'text-end', render: (row) => formatGuarani(row.vat_withholding_amount) },
            { key: 'income_wh', header: 'Ret. IRE', className: 'text-end', render: (row) => formatGuarani(row.income_withholding_amount) },
            { key: 'credited', header: 'Acreditado', className: 'text-end', render: (row) => formatGuarani(row.credited_amount) },
          ]}
        />
      </div>
      <div className="mb-3">
        <DataTable
          title="Gastos bancarios por cuenta"
          rows={report.bank_charges_by_account}
          rowKey={(row) => row.bank_account_name}
          emptyMessage="No hay gastos bancarios en el período."
          columns={[
            { key: 'account', header: 'Cuenta', render: (row) => row.bank_account_name },
            { key: 'count', header: 'Acreditaciones', className: 'text-end', render: (row) => row.settlements_count },
            { key: 'charges', header: 'Gastos', className: 'text-end', render: (row) => formatGuarani(row.bank_charges) },
          ]}
        />
      </div>
      <DataTable
        title="Detalle de los gastos bancarios"
        rows={report.bank_charges_detail}
        rowKey={(row) => `${row.type}:${row.id}`}
        emptyMessage="No hay gastos bancarios en el período."
        columns={[
          { key: 'credited_on', header: 'Acreditación', render: (row) => formatDate(row.credited_on) },
          { key: 'type', header: 'Tipo', render: (row) => `${row.type_label} ${row.code ?? ''}` },
          { key: 'payer', header: 'Pagador', render: (row) => row.payer ?? '—' },
          { key: 'account', header: 'Cuenta', render: (row) => row.bank_account_name ?? '—' },
          { key: 'charges', header: 'Gastos', className: 'text-end', render: (row) => formatGuarani(row.bank_charges) },
        ]}
      />
    </>
  )
}

function DifferencesView({ params }: { params: ReportParams }) {
  const query = useQuery({
    queryKey: ['reports', 'settlements', 'differences', params],
    queryFn: () => reportsApi.settlementsDifferences(params),
    placeholderData: keepPreviousData,
  })

  return <ReportView query={query}>{(report) => <Differences report={report} />}</ReportView>
}

function Differences({ report }: { report: SettlementsDifferencesReport }) {
  const { totals } = report

  return (
    <>
      <p className="text-secondary">
        Acreditaciones, liquidaciones y lotes con diferencia, por la fecha de acreditación, incluidos los que esperan
        aprobación. Positiva: llegó de más; negativa: llegó de menos. Una diferencia en contra queda pendiente en la factura.
      </p>
      <div className="row row-cards mb-3">
        <StatTile label="De más" value={formatGuarani(totals.positive_amount)} hint={`${totals.positive_count} diferencia(s)`} />
        <StatTile label="De menos" value={formatGuarani(totals.negative_amount)} hint={`${totals.negative_count} diferencia(s)`} />
        <StatTile label="Neto" value={formatGuarani(totals.net_amount)} hint={`${totals.differences_count} en total`} />
      </div>
      <div className="mb-3">
        <DataTable
          title="Por tipo"
          rows={report.by_type}
          rowKey={(row) => row.type}
          emptyMessage="No hay diferencias en el período."
          columns={[
            { key: 'type', header: 'Tipo', render: (row) => row.type_label },
            { key: 'count', header: 'Diferencias', className: 'text-end', render: (row) => row.differences_count },
            { key: 'amount', header: 'Neto', className: 'text-end', render: (row) => formatGuarani(row.difference_amount) },
          ]}
        />
      </div>
      <DataTable
        title="Diferencias"
        rows={report.differences}
        rowKey={(row) => `${row.type}:${row.id}`}
        emptyMessage="No hay diferencias en el período."
        columns={[
          { key: 'credited_on', header: 'Acreditación', render: (row) => formatDate(row.credited_on) },
          {
            key: 'type',
            header: 'Tipo',
            render: (row) => (
              <>
                <div>
                  {row.type_label} {row.code ?? ''}
                </div>
                <div className="small text-secondary">{row.payer ?? '—'}</div>
              </>
            ),
          },
          { key: 'account', header: 'Cuenta', render: (row) => row.bank_account_name ?? '—' },
          { key: 'expected', header: 'Esperado', className: 'text-end', render: (row) => formatGuarani(row.expected_amount) },
          { key: 'credited', header: 'Acreditado', className: 'text-end', render: (row) => formatGuarani(row.credited_amount) },
          { key: 'charges', header: 'Gastos', className: 'text-end', render: (row) => formatGuarani(row.bank_charges) },
          {
            key: 'difference',
            header: 'Diferencia',
            className: 'text-end',
            render: (row) => (
              <span className={row.difference_amount.startsWith('-') ? 'text-danger' : 'text-success'}>{formatGuarani(row.difference_amount)}</span>
            ),
          },
          {
            key: 'reason',
            header: 'Motivo',
            render: (row) => (
              <>
                <div>{row.difference_reason ?? '—'}</div>
                <div className="small text-secondary">
                  {row.status_label}
                  {row.approved_by ? ` · aprobó ${row.approved_by}` : row.requested_by ? ` · pidió ${row.requested_by}` : ''}
                </div>
              </>
            ),
          },
        ]}
      />
    </>
  )
}
