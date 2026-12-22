import { Link } from 'react-router-dom'
import { IconCheck, IconPencil, IconPlus } from '@tabler/icons-react'
import type { Column } from '@/components/ui/DataTable'
import { IconButton } from '@/components/ui/IconButton'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { FOLLOW_UP_STATUS, PROMISE_STATUS, type CollectionAction } from '@/features/collections/api'
import { formatDate, formatDateTime, formatGuarani } from '@/lib/format'

interface Options {
  showClient: boolean
  canOpenClient?: boolean
  /** ASE-02: el cliente de una aseguradora vigente enlaza a la ficha de la aseguradora. */
  canOpenInsurer?: boolean
  onEdit?: (action: CollectionAction) => void
  onComplete?: (action: CollectionAction) => void
  onRegisterNext?: (action: CollectionAction) => void
}

/** Columnas de las gestiones de cobranza (ficha del cliente y pantalla "Cobranza"). Estados y montos, de la API. */
export function collectionActionColumns({ showClient, canOpenClient, canOpenInsurer, onEdit, onComplete, onRegisterNext }: Options): Column<CollectionAction>[] {
  const columns: Column<CollectionAction>[] = []

  if (showClient) {
    columns.push({
      key: 'client',
      header: 'Cliente',
      render: (action) => {
        const insurer = action.client.insurer
        const name =
          insurer && canOpenInsurer ? (
            <Link to={`/insurers/${insurer.id}`}>{action.client.display_name}</Link>
          ) : canOpenClient ? (
            <Link to={`/clients/${action.client.id}`}>{action.client.display_name}</Link>
          ) : (
            action.client.display_name
          )

        return (
          <>
            <div>
              {name} {insurer && <span className="badge bg-azure-lt ms-1">Aseguradora</span>}
            </div>
            <div className="small text-secondary">{action.client.phone}</div>
          </>
        )
      },
    })
  }

  columns.push(
    {
      key: 'contact',
      header: 'Contacto',
      render: (action) => (
        <>
          <div className="text-nowrap">{formatDateTime(action.contacted_at)}</div>
          <div className="small text-secondary">
            {action.channel.label}
            {action.contact_name ? ` · ${action.contact_name}` : ''}
            {action.invoice ? ` · ${action.invoice.number}` : ''}
          </div>
          {action.invoice?.claim && (
            <div className="small text-secondary">
              Siniestro {action.invoice.claim.claim_number ?? action.invoice.claim.code}
              {action.invoice.claim.plate ? ` · ${action.invoice.claim.plate}` : ''}
            </div>
          )}
        </>
      ),
    },
    {
      key: 'result',
      header: 'Resultado',
      render: (action) => (
        <>
          <div>{action.result.label}</div>
          {action.notes && <div className="small text-secondary text-truncate" style={{ maxWidth: '22rem' }} title={action.notes}>{action.notes}</div>}
        </>
      ),
    },
    {
      key: 'promise',
      header: 'Promesa',
      render: (action) =>
        action.promise_status ? (
          <>
            <div className="text-nowrap">
              {formatGuarani(action.promised_amount)} al {formatDate(action.promised_date)}
            </div>
            <div className="small">
              <StatusBadge value={action.promise_status.value} map={PROMISE_STATUS} />{' '}
              <span className="text-secondary">pagado {formatGuarani(action.promise_paid)}</span>
            </div>
          </>
        ) : (
          <span className="text-secondary">—</span>
        ),
    },
    {
      key: 'follow_up',
      header: 'Seguimiento',
      render: (action) =>
        action.follow_up_status ? (
          <>
            <div className="text-nowrap">
              {formatDate(action.next_contact_date)} <StatusBadge value={action.follow_up_status.value} map={FOLLOW_UP_STATUS} />
            </div>
            <div className="small text-secondary">{action.assigned_to?.name ?? '—'}</div>
          </>
        ) : (
          <span className="text-secondary">—</span>
        ),
    },
  )

  if (onEdit || onComplete || onRegisterNext) {
    columns.push({
      key: 'actions',
      header: <span className="visually-hidden">Acciones</span>,
      className: 'w-1 text-nowrap',
      render: (action) => (
        <div className="btn-list flex-nowrap">
          {onComplete && action.follow_up_status?.value === 'pending' && (
            <IconButton label="Marcar seguimiento hecho" icon={IconCheck} onClick={() => onComplete(action)} />
          )}
          {onRegisterNext && <IconButton label="Registrar la gestión siguiente" icon={IconPlus} onClick={() => onRegisterNext(action)} />}
          {onEdit && <IconButton label="Editar" icon={IconPencil} onClick={() => onEdit(action)} />}
        </div>
      ),
    })
  }

  return columns
}
