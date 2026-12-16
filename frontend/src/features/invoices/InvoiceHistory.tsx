import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconHistory } from '@tabler/icons-react'
import { Pagination } from '@/components/ui/Pagination'
import { EmptyState, ErrorState, LoadingState } from '@/components/ui/States'
import { useAuth } from '@/features/auth/useAuth'
import { invoicesApi, type Invoice, type InvoiceHistoryEntry } from '@/features/invoices/api'
import { formatDateTime } from '@/lib/format'

/**
 * Historial de la factura (FAC-06): lo que pasó con la factura, sus líneas, pagos, notas de crédito (con sus adjuntos),
 * retenciones y solicitudes de anulación, desde la auditoría. Se carga al abrirlo y solo con `invoices.history`.
 */
export function InvoiceHistoryCard({ invoice }: { invoice: Pick<Invoice, 'id'> }) {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const [page, setPage] = useState(1)

  const query = useQuery({
    queryKey: ['invoices', 'history', invoice.id, page],
    queryFn: () => invoicesApi.history(invoice.id, page),
    enabled: open,
    placeholderData: keepPreviousData,
  })

  if (!can('invoices.history')) return null

  return (
    <div className="card mt-3">
      <div className="card-header">
        <h3 className="card-title">Historial</h3>
        <div className="card-actions">
          <button type="button" className="btn btn-sm btn-ghost-primary" aria-expanded={open} onClick={() => setOpen((value) => !value)}>
            <IconHistory size={16} className="me-1" aria-hidden="true" />
            {open ? 'Ocultar historial' : 'Ver historial'}
          </button>
        </div>
      </div>
      {open && (
        <div className="card-body">
          {query.isPending ? (
            <LoadingState />
          ) : query.isError ? (
            <ErrorState error={query.error} onRetry={() => void query.refetch()} />
          ) : query.data.items.length === 0 ? (
            <EmptyState title="Sin registros" message="Todavía no hay movimientos registrados para esta factura." />
          ) : (
            <>
              <ul className="list-unstyled mb-3">
                {query.data.items.map((entry) => (
                  <HistoryEntry key={entry.id} entry={entry} />
                ))}
              </ul>
              <Pagination pagination={query.data.pagination} onPageChange={setPage} />
            </>
          )}
        </div>
      )}
    </div>
  )
}

function HistoryEntry({ entry }: { entry: InvoiceHistoryEntry }) {
  return (
    <li className="border-bottom py-2">
      <div className="d-flex flex-wrap align-items-baseline gap-2">
        <span className="fw-medium">{entry.summary}</span>
        <span className="ms-auto small text-secondary text-nowrap">
          {formatDateTime(entry.created_at)}
          {entry.user ? ` · ${entry.user.name}` : ' · Sistema'}
        </span>
      </div>
      <div className="small text-secondary">{entry.subject.label}</div>
      {entry.changes.length > 0 && (
        <dl className="row small mb-0 mt-1">
          {entry.changes.map((change) => (
            <div key={change.field} className="col-12 d-flex flex-wrap gap-1">
              <dt className="fw-normal text-secondary">{change.label}:</dt>
              <dd className="mb-0 text-break">
                {change.old ?? '—'} → {change.new ?? '—'}
              </dd>
            </div>
          ))}
        </dl>
      )}
    </li>
  )
}
