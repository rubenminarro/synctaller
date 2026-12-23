import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { DataTable } from '@/components/ui/DataTable'
import { useAuth } from '@/features/auth/useAuth'
import { reportsApi, type InsurersReport, type InsurersReportInsurer } from '@/features/reports/api'
import { ReportView, StatTile } from '@/features/reports/ReportParts'
import type { ReportViewProps } from '@/features/reports/ReportsPage'
import { formatDate, formatDecimal, formatGuarani, formatMoney, formatPercent, formatPeriod } from '@/lib/format'

/**
 * Aseguradoras del período (ASE-03): volumen, montos, tiempo de autorización, días de cobro, motivos de rechazo,
 * cuentas por cobrar a hoy y, con `work-orders.view-economics`, la rentabilidad. Todo lo calcula el backend.
 */
export function InsurersReportView({ params }: ReportViewProps) {
  const query = useQuery({
    queryKey: ['reports', 'insurers', params],
    queryFn: () => reportsApi.insurers(params),
    placeholderData: keepPreviousData,
  })

  return <ReportView query={query}>{(report) => <Insurers report={report} />}</ReportView>
}

/** Cifras apiladas con su rótulo, en una celda. */
function Stack({ rows }: { rows: [string, ReactNode][] }) {
  return (
    <div className="small">
      {rows.map(([label, value]) => (
        <div key={label} className="d-flex justify-content-between gap-2 text-nowrap">
          <span className="text-secondary">{label}</span>
          <span>{value}</span>
        </div>
      ))}
    </div>
  )
}

/** Días promedio con un decimal; sin medición, "sin dato" (nunca cero). */
function days(value: string | null): string {
  return value === null ? 'sin dato' : `${formatDecimal(value, 1)} días`
}

/** "1 factura", "2 facturas". */
function count(value: number, singular: string, plural: string): string {
  return `${value} ${value === 1 ? singular : plural}`
}

function paymentTerm(value: number | null): string {
  return value === null ? '30 días (predeterminado)' : `${value} días`
}

function InsurerName({ row, canOpen }: { row: Pick<InsurersReportInsurer, 'insurer_id' | 'insurer_name' | 'insurer_code' | 'insurer_status'>; canOpen: boolean }) {
  const name = row.insurer_name ?? row.insurer_code
  const deleted = row.insurer_status === 'Eliminada'

  return (
    <>
      {canOpen && !deleted ? <Link to={`/insurers/${row.insurer_id}`}>{name}</Link> : name}
      <div className="small text-secondary">
        {row.insurer_code}
        {row.insurer_status !== 'Activa' && <span className="badge bg-secondary-lt ms-1">{row.insurer_status}</span>}
      </div>
    </>
  )
}

function Insurers({ report }: { report: InsurersReport }) {
  const { can } = useAuth()
  const canOpen = can('insurers.show')
  const { totals, receivables_as_of_today: receivables, profitability } = report

  return (
    <>
      <p className="text-secondary">
        {formatPeriod(report.period)} · siniestros por fecha del siniestro, también los cancelados. Presupuestado y autorizado sin
        IVA; facturado neto, cobrado y saldo con IVA (el saldo, solo el de los siniestros del período).
      </p>
      <div className="row row-cards mb-3">
        <StatTile
          label="Siniestros"
          value={totals.claims_count}
          hint={[
            count(totals.open_claims_count, 'abierto', 'abiertos'),
            count(totals.closed_claims_count, 'cerrado', 'cerrados'),
            count(totals.cancelled_claims_count, 'cancelado', 'cancelados'),
          ].join(' · ')}
        />
        <StatTile
          label="Autorizado (sin IVA)"
          value={formatMoney(totals.authorized_total)}
          hint={`${formatPercent(totals.authorized_percentage)} de ${formatMoney(totals.budgeted_insurer)}`}
        />
        <StatTile
          label="Facturado a aseguradoras"
          value={formatGuarani(totals.invoiced_insurer)}
          hint={`cobrado ${formatGuarani(totals.collected_insurer)} · saldo ${formatGuarani(totals.balance_insurer)}`}
        />
        <StatTile
          label="Tiempo de autorización"
          value={days(totals.authorization_average_days)}
          hint={`${totals.authorization_measured_count} medidos · ${totals.authorization_without_data_count} sin dato`}
        />
      </div>

      <DataTable
        title="Por aseguradora"
        rows={report.insurers}
        rowKey={(row) => row.insurer_id}
        emptyMessage="No hay siniestros en el período."
        columns={[
          { key: 'insurer', header: 'Aseguradora', render: (row) => <InsurerName row={row} canOpen={canOpen} /> },
          {
            key: 'claims',
            header: 'Siniestros',
            render: (row) => (
              <Stack
                rows={[
                  ['Total', row.claims_count],
                  ['Abiertos', row.open_claims_count],
                  ['Cerrados', row.closed_claims_count],
                  ['Cancelados', row.cancelled_claims_count],
                ]}
              />
            ),
          },
          {
            key: 'authorization',
            header: 'Autorización (sin IVA)',
            render: (row) => (
              <Stack
                rows={[
                  ['Presup.', formatMoney(row.budgeted_insurer)],
                  ['Autoriz.', formatMoney(row.authorized_total)],
                  ['%', formatPercent(row.authorized_percentage)],
                  ['Dif.', formatMoney(row.authorization_difference)],
                ]}
              />
            ),
          },
          {
            key: 'billing',
            header: 'Facturación (con IVA)',
            render: (row) => (
              <Stack
                rows={[
                  ['Fact.', formatGuarani(row.invoiced_insurer)],
                  ['Cobr.', formatGuarani(row.collected_insurer)],
                  ['Saldo', formatGuarani(row.balance_insurer)],
                ]}
              />
            ),
          },
          {
            key: 'times',
            header: 'Tiempos',
            render: (row) => (
              <Stack
                rows={[
                  [
                    'Autorización',
                    row.authorization_average_days === null
                      ? 'sin dato'
                      : `${days(row.authorization_average_days)} (${row.authorization_min_days}–${row.authorization_max_days})`,
                  ],
                  ['Medidos · sin dato', `${row.authorization_measured_count} · ${row.authorization_without_data_count}`],
                  ['Cobro', `${days(row.collection_average_days)} (${row.collection_measured_count} saldadas)`],
                  ['Plazo de pago', paymentTerm(row.payment_term_days)],
                  [
                    'Con saldo',
                    row.unsettled_invoices_count === 0
                      ? '—'
                      : `${row.unsettled_invoices_count} (máx. ${row.unsettled_max_days_overdue ?? 0} días vencido)`,
                  ],
                ]}
              />
            ),
          },
        ]}
      />

      <div className="row row-cards mt-1">
        <div className="col-lg-5">
          <DataTable
            title="Motivos de rechazo"
            rows={report.rejection_reasons}
            rowKey={(row) => row.reason ?? 'none'}
            emptyMessage="No hay líneas rechazadas ni ajustadas."
            columns={[
              { key: 'reason', header: 'Motivo', render: (row) => row.reason_label },
              { key: 'lines', header: 'Líneas', className: 'text-end', render: (row) => row.lines_count },
              { key: 'amount', header: 'Presupuestado (sin IVA)', className: 'text-end', render: (row) => formatMoney(row.budgeted_total) },
            ]}
          />
        </div>
        <div className="col-lg-7">
          <DataTable
            title="Motivos por aseguradora"
            rows={report.rejection_reasons_by_insurer}
            rowKey={(row) => `${row.insurer_id}-${row.reason ?? 'none'}`}
            emptyMessage="No hay líneas rechazadas ni ajustadas."
            columns={[
              { key: 'insurer', header: 'Aseguradora', render: (row) => row.insurer_name ?? '—' },
              { key: 'reason', header: 'Motivo', render: (row) => row.reason_label },
              { key: 'lines', header: 'Líneas', className: 'text-end', render: (row) => row.lines_count },
              { key: 'amount', header: 'Presupuestado (sin IVA)', className: 'text-end', render: (row) => formatMoney(row.budgeted_total) },
            ]}
          />
        </div>
      </div>

      <div className="mt-3">
        <DataTable
          title={`Cuentas por cobrar a hoy (${formatDate(receivables.as_of)}, con IVA)`}
          rows={receivables.insurers}
          rowKey={(row) => row.insurer_id}
          emptyMessage="Las aseguradoras no tienen saldo pendiente."
          columns={[
            { key: 'insurer', header: 'Aseguradora', render: (row) => <InsurerName row={row} canOpen={canOpen} /> },
            {
              key: 'balance',
              header: 'Saldo',
              className: 'text-end',
              render: (row) => (
                <>
                  {formatGuarani(row.balance)}
                  <div className="small text-secondary">{count(row.invoices_count, 'factura', 'facturas')}</div>
                </>
              ),
            },
            { key: 'overdue', header: 'Vencido', className: 'text-end', render: (row) => formatGuarani(row.overdue) },
            {
              key: 'aging',
              header: 'Antigüedad',
              render: (row) => (
                <Stack
                  rows={[
                    ['Al día', formatGuarani(row.not_overdue)],
                    ['1 a 30', formatGuarani(row.days_1_30)],
                    ['31 a 60', formatGuarani(row.days_31_60)],
                    ['61 a 90', formatGuarani(row.days_61_90)],
                    ['Más de 90', formatGuarani(row.days_over_90)],
                  ]}
                />
              ),
            },
            { key: 'max', header: 'Máx. días vencido', className: 'text-end', render: (row) => row.max_days_overdue },
          ]}
        />
        <p className="small text-secondary mt-2">
          Total por cobrar a aseguradoras: {formatGuarani(receivables.totals.balance)}, vencido {formatGuarani(receivables.totals.overdue)}.
          No depende del período.
        </p>
      </div>

      {profitability && (
        <div className="mt-3">
          <DataTable
            title="Rentabilidad de las OT (sin IVA)"
            rows={profitability.insurers}
            rowKey={(row) => row.insurer_id}
            emptyMessage="No hay OT de los siniestros del período."
            columns={[
              { key: 'insurer', header: 'Aseguradora', render: (row) => row.insurer_name ?? '—' },
              { key: 'sale', header: 'Venta', className: 'text-end', render: (row) => formatMoney(row.sale_total) },
              { key: 'cost', header: 'Costo', className: 'text-end', render: (row) => formatMoney(row.cost_total) },
              {
                key: 'margin',
                header: 'Margen',
                className: 'text-end',
                render: (row) => (
                  <>
                    {formatMoney(row.gross_margin)}
                    <div className="small text-secondary">{formatPercent(row.margin_percentage)}</div>
                  </>
                ),
              },
              {
                key: 'work_orders',
                header: 'OT',
                render: (row) => (
                  <Stack
                    rows={[
                      ['Total', row.work_orders_count],
                      ['Sin cierre', row.without_closing_count],
                      ['Costo incompleto', row.incomplete_cost_count],
                    ]}
                  />
                ),
              },
            ]}
          />
          <p className="small text-secondary mt-2">
            Es la rentabilidad de la OT entera (cierre económico), también la porción que paga el dueño, no solo la de la
            aseguradora. Total: venta {formatMoney(profitability.totals.sale_total)}, margen{' '}
            {formatMoney(profitability.totals.gross_margin)} ({formatPercent(profitability.totals.margin_percentage)}).
          </p>
        </div>
      )}
    </>
  )
}
