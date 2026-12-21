import { Link } from 'react-router-dom'
import { useAuth } from '@/features/auth/useAuth'
import type { ReconciliationRef } from '@/features/reconciliation/api'
import { formatDate } from '@/lib/format'

/**
 * "Conciliado (período)" en una acreditación, una liquidación o un lote (CON-04): mientras la marca una conciliación
 * vigente no se anula (regla 13), así que la pantalla oculta "Anular"; el backend lo valida igual.
 */
export function ReconciledBadge({ reconciliation }: { reconciliation: ReconciliationRef | null | undefined }) {
  const { can } = useAuth()
  if (!reconciliation) return null

  const label = `Conciliado (${formatDate(reconciliation.period_start)} al ${formatDate(reconciliation.period_end)})`

  return can('bank-reconciliations.index') ? (
    <Link to={`/bank-reconciliations/${reconciliation.id}`} className="badge bg-teal-lt text-decoration-none" title={reconciliation.bank_account_name ?? undefined}>
      {label}
    </Link>
  ) : (
    <span className="badge bg-teal-lt">{label}</span>
  )
}
