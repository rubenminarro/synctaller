import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { DataTable } from '@/components/ui/DataTable'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { useAuth } from '@/features/auth/useAuth'
import { COLLECTION_RECIPIENT_TYPES, COLLECTION_RESULTS, agendaParams, collectionsApi, type CollectionAction } from '@/features/collections/api'
import { collectionActionColumns } from '@/features/collections/collectionActionColumns'
import { EditCollectionActionModal, RegisterCollectionActionModal } from '@/features/collections/CollectionActionForms'
import { useCompleteFollowUp } from '@/features/collections/useCompleteFollowUp'

/**
 * Cobranza (COB-06): la agenda de seguimientos hasta hoy ("Míos" o "Todos"), las promesas incumplidas y el listado de
 * gestiones con sus filtros. Desde cada fila: abrir el cliente, registrar la gestión siguiente y marcar el seguimiento.
 */
export function CollectionsPage() {
  const { can, user } = useAuth()
  const [mine, setMine] = useState(true)
  const [agendaPage, setAgendaPage] = useState(1)
  const [brokenPage, setBrokenPage] = useState(1)
  const [page, setPage] = useState(1)
  const [result, setResult] = useState('')
  const [promiseStatus, setPromiseStatus] = useState('')
  const [recipientType, setRecipientType] = useState('')
  const [registering, setRegistering] = useState<{ id: number; name: string } | null>(null)
  const [editing, setEditing] = useState<CollectionAction | null>(null)
  const complete = useCompleteFollowUp()

  const agenda = agendaParams(mine, user?.id, agendaPage)
  const brokenParams = { promise_status: 'broken', page: brokenPage, per_page: 5 }
  const listParams = { recipient_type: recipientType, result, promise_status: promiseStatus, page, per_page: 10 }
  const agendaQuery = useQuery({ queryKey: ['collection-actions', 'list', agenda], queryFn: () => collectionsApi.list(agenda), placeholderData: keepPreviousData })
  const brokenQuery = useQuery({ queryKey: ['collection-actions', 'list', brokenParams], queryFn: () => collectionsApi.list(brokenParams), placeholderData: keepPreviousData })
  const listQuery = useQuery({ queryKey: ['collection-actions', 'list', listParams], queryFn: () => collectionsApi.list(listParams), placeholderData: keepPreviousData })

  const columns = collectionActionColumns({
    showClient: true,
    canOpenClient: can('clients.show'),
    canOpenInsurer: can('insurers.show'),
    onEdit: can('collection-actions.update') ? setEditing : undefined,
    onComplete: can('collection-actions.update') && !complete.isPending ? (action) => complete.mutate(action.id) : undefined,
    onRegisterNext: can('collection-actions.store') ? (action) => setRegistering({ id: action.client.id, name: action.client.display_name }) : undefined,
  })

  return (
    <>
      <PageHeader pretitle="Caja" title="Cobranza" />
      <PageBody>
        <div className="d-flex flex-column gap-3">
          <DataTable
            title="Seguimientos hasta hoy"
            columns={columns}
            rows={agendaQuery.data?.items}
            rowKey={(action) => action.id}
            isLoading={agendaQuery.isFetching}
            error={agendaQuery.error}
            onRetry={() => void agendaQuery.refetch()}
            pagination={agendaQuery.data?.pagination}
            onPageChange={setAgendaPage}
            emptyMessage={mine ? 'No tiene seguimientos pendientes para hoy.' : 'No hay seguimientos pendientes para hoy.'}
            toolbar={
              <div className="btn-group ms-auto" role="group" aria-label="Responsable">
                {[
                  { value: true, label: 'Míos' },
                  { value: false, label: 'Todos' },
                ].map((option) => (
                  <button
                    key={option.label}
                    type="button"
                    className={`btn btn-sm ${mine === option.value ? 'btn-primary' : 'btn-outline-primary'}`}
                    aria-pressed={mine === option.value}
                    onClick={() => {
                      setMine(option.value)
                      setAgendaPage(1)
                    }}
                  >
                    {option.label}
                  </button>
                ))}
              </div>
            }
          />

          <DataTable
            title="Promesas incumplidas"
            columns={columns}
            rows={brokenQuery.data?.items}
            rowKey={(action) => action.id}
            isLoading={brokenQuery.isFetching}
            error={brokenQuery.error}
            onRetry={() => void brokenQuery.refetch()}
            pagination={brokenQuery.data?.pagination}
            onPageChange={setBrokenPage}
            emptyMessage="No hay promesas incumplidas."
          />

          <DataTable
            title="Gestiones"
            columns={columns}
            rows={listQuery.data?.items}
            rowKey={(action) => action.id}
            isLoading={listQuery.isFetching}
            error={listQuery.error}
            onRetry={() => void listQuery.refetch()}
            pagination={listQuery.data?.pagination}
            onPageChange={setPage}
            emptyMessage="No hay gestiones con esos filtros."
            toolbar={
              <div className="d-flex gap-2 ms-auto">
                <select
                  className="form-select form-select-sm w-auto"
                  aria-label="Destinatario"
                  value={recipientType}
                  onChange={(event) => {
                    setRecipientType(event.target.value)
                    setPage(1)
                  }}
                >
                  <option value="">Todos los destinatarios</option>
                  {Object.entries(COLLECTION_RECIPIENT_TYPES).map(([value, label]) => (
                    <option key={value} value={value}>
                      {label}
                    </option>
                  ))}
                </select>
                <select
                  className="form-select form-select-sm w-auto"
                  aria-label="Resultado"
                  value={result}
                  onChange={(event) => {
                    setResult(event.target.value)
                    setPage(1)
                  }}
                >
                  <option value="">Todos los resultados</option>
                  {Object.entries(COLLECTION_RESULTS).map(([value, label]) => (
                    <option key={value} value={value}>
                      {label}
                    </option>
                  ))}
                </select>
                <select
                  className="form-select form-select-sm w-auto"
                  aria-label="Estado de la promesa"
                  value={promiseStatus}
                  onChange={(event) => {
                    setPromiseStatus(event.target.value)
                    setPage(1)
                  }}
                >
                  <option value="">Todas las promesas</option>
                  <option value="pending">Pendientes</option>
                  <option value="kept">Cumplidas</option>
                  <option value="broken">Incumplidas</option>
                </select>
              </div>
            }
          />
        </div>
      </PageBody>

      {registering && <RegisterCollectionActionModal client={registering} onClose={() => setRegistering(null)} />}
      {editing && <EditCollectionActionModal action={editing} onClose={() => setEditing(null)} />}
    </>
  )
}
