import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { DataTable } from '@/components/ui/DataTable'
import { reportsApi } from '@/features/reports/api'
import { ReportView, StatTile } from '@/features/reports/ReportParts'
import type { ReportViewProps } from '@/features/reports/ReportsPage'
import { formatDate, formatGuarani } from '@/lib/format'

/**
 * Documentos sin copia de los datos del emisor (FAC-01): facturas emitidas o anuladas y notas de crédito registradas
 * antes de que el sistema la guardara. No se completan (D-06): su PDF muestra los datos actuales con una leyenda.
 */
export function IssuerSnapshotsReportView({ params }: ReportViewProps) {
  const query = useQuery({
    queryKey: ['reports', 'issuer-snapshots', params],
    queryFn: () => reportsApi['issuer-snapshots'](params),
    placeholderData: keepPreviousData,
  })

  return (
    <ReportView query={query}>
      {(report) => (
        <>
          <p className="text-secondary">
            Documentos anteriores a la copia de los datos del emisor. No se completan con los datos actuales: el PDF de la
            factura los muestra con una leyenda que lo aclara.
          </p>
          <div className="row row-cards mb-3">
            <StatTile label="Facturas" value={report.totals.invoices_count} />
            <StatTile label="Notas de crédito" value={report.totals.credit_notes_count} />
          </div>
          <div className="mb-3">
            <DataTable
              title="Facturas"
              rows={report.invoices}
              rowKey={(row) => row.invoice_id}
              emptyMessage="Todas las facturas emitidas tienen copia del emisor."
              columns={[
                {
                  key: 'number',
                  header: 'Número',
                  render: (row) => <Link to={`/invoices/${row.invoice_id}`}>{row.number}</Link>,
                },
                { key: 'issue_date', header: 'Emisión', render: (row) => formatDate(row.issue_date) },
                { key: 'customer', header: 'Cliente', render: (row) => row.customer_name },
                { key: 'status', header: 'Estado', render: (row) => row.status },
                { key: 'total', header: 'Total', className: 'text-end', render: (row) => formatGuarani(row.total) },
              ]}
            />
          </div>
          <DataTable
            title="Notas de crédito"
            rows={report.credit_notes}
            rowKey={(row) => row.credit_note_id}
            emptyMessage="Todas las notas de crédito tienen copia del emisor."
            columns={[
              { key: 'number', header: 'Número', render: (row) => row.number },
              { key: 'stamp', header: 'Timbrado', render: (row) => row.stamp_number ?? '—' },
              { key: 'issue_date', header: 'Emisión', render: (row) => formatDate(row.issue_date) },
              { key: 'invoice', header: 'Factura', render: (row) => row.invoice_number ?? '—' },
              { key: 'status', header: 'Estado', render: (row) => row.status },
              { key: 'total', header: 'Total', className: 'text-end', render: (row) => formatGuarani(row.total) },
            ]}
          />
        </>
      )}
    </ReportView>
  )
}
