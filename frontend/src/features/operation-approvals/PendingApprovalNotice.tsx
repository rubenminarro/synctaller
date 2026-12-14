import type { QueryKey } from '@tanstack/react-query'
import { IconHourglass } from '@tabler/icons-react'
import { useAuth } from '@/features/auth/useAuth'
import { operationApprovalsApi, type PendingApproval } from '@/features/operation-approvals/api'
import { formatDateTime } from '@/lib/format'
import { useApiMutation } from '@/lib/useApiMutation'

/**
 * Anulación pendiente de aprobación (SEG-04): mientras espera, el documento sigue vigente y no se puede volver a
 * pedir. Quien la pidió puede retirarla; la aprueba o rechaza otro usuario desde la bandeja de aprobaciones.
 */
export function PendingApprovalNotice({
  pending,
  invalidate,
  compact = false,
}: {
  pending: PendingApproval
  invalidate: QueryKey[]
  compact?: boolean
}) {
  const { user } = useAuth()
  const withdraw = useApiMutation(() => operationApprovalsApi.withdraw(pending.id), {
    invalidate: [...invalidate, ['operation-approvals']],
    successMessage: 'Solicitud retirada.',
  })
  const mine = !!user && pending.requested_by?.id === user.id

  return (
    <div className={`alert alert-warning d-flex align-items-center gap-2 ${compact ? 'py-2 mb-0 mt-2' : ''}`} role="status">
      <IconHourglass size={18} className="flex-shrink-0" aria-hidden="true" />
      <div className="me-auto">
        <strong>Anulación pendiente de aprobación.</strong>{' '}
        <span className="text-secondary">
          La pidió {pending.requested_by?.name ?? 'otro usuario'} el {formatDateTime(pending.requested_at)}; la debe aprobar otro usuario.
        </span>
      </div>
      {mine && (
        <button
          type="button"
          className="btn btn-sm btn-outline-secondary text-nowrap flex-shrink-0"
          onClick={() => withdraw.mutate()}
          disabled={withdraw.isPending}
        >
          Retirar solicitud
        </button>
      )}
    </div>
  )
}
