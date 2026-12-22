import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconPlus } from '@tabler/icons-react'
import { DataTable } from '@/components/ui/DataTable'
import { useAuth } from '@/features/auth/useAuth'
import { collectionsApi, type CollectionAction } from '@/features/collections/api'
import { collectionActionColumns } from '@/features/collections/collectionActionColumns'
import { EditCollectionActionModal, RegisterCollectionActionModal } from '@/features/collections/CollectionActionForms'
import { useCompleteFollowUp } from '@/features/collections/useCompleteFollowUp'

/**
 * Gestiones de cobranza de un cliente (COB-06, ficha del cliente): historial, alta, edición y seguimiento. En la ficha de
 * la aseguradora (ASE-02) es el cliente de la aseguradora, con sus contactos como sugerencia.
 */
export function ClientCollectionActionsCard({ client, contacts }: { client: { id: number; name: string }; contacts?: string[] }) {
  const { can } = useAuth()
  const [page, setPage] = useState(1)
  const [registering, setRegistering] = useState(false)
  const [editing, setEditing] = useState<CollectionAction | null>(null)
  const complete = useCompleteFollowUp()

  const params = { client_id: client.id, page, per_page: 10 }
  const query = useQuery({
    queryKey: ['collection-actions', 'list', params],
    queryFn: () => collectionsApi.list(params),
    placeholderData: keepPreviousData,
  })

  return (
    <>
      <DataTable
        title="Gestiones de cobranza"
        columns={collectionActionColumns({
          showClient: false,
          onEdit: can('collection-actions.update') ? setEditing : undefined,
          onComplete: can('collection-actions.update') && !complete.isPending ? (action) => complete.mutate(action.id) : undefined,
        })}
        rows={query.data?.items}
        rowKey={(action) => action.id}
        isLoading={query.isFetching}
        error={query.error}
        onRetry={() => void query.refetch()}
        pagination={query.data?.pagination}
        onPageChange={setPage}
        emptyMessage="Todavía no hay gestiones de cobranza con este cliente."
        toolbar={
          can('collection-actions.store') && (
            <button type="button" className="btn btn-primary btn-sm ms-auto" onClick={() => setRegistering(true)}>
              <IconPlus size={16} className="me-1" aria-hidden="true" />
              Registrar gestión
            </button>
          )
        }
      />
      {registering && <RegisterCollectionActionModal client={client} contacts={contacts} onClose={() => setRegistering(false)} />}
      {editing && <EditCollectionActionModal action={editing} onClose={() => setEditing(null)} />}
    </>
  )
}
