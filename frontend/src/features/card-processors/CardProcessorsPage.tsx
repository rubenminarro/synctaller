import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconPencil, IconPlus, IconTrash } from '@tabler/icons-react'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { DeleteDialog } from '@/components/ui/DeleteDialog'
import { SwitchField, TextareaField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { IconButton } from '@/components/ui/IconButton'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { StatusBadge, type StatusMap } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { cardProcessorsApi, type CardProcessor } from '@/features/card-processors/api'
import { cardProcessorInput } from '@/features/card-processors/processorInput'
import { useApiMutation } from '@/lib/useApiMutation'
import { useListParams } from '@/lib/useListParams'
import { validationErrors } from '@/services/api'

const STATUS: StatusMap = {
  active: { label: 'Activa', color: 'green' },
  inactive: { label: 'Inactiva', color: 'secondary' },
}

/**
 * Procesadoras de tarjeta (CON-02b): las que liquidan los cobros con tarjeta y emiten la factura-liquidación de su
 * comisión. Configurarlas es solo del administrador; el cajero las consulta.
 */
export function CardProcessorsPage() {
  const { can } = useAuth()
  const list = useListParams()
  const [active, setActive] = useState('')
  const [editing, setEditing] = useState<CardProcessor | 'new' | null>(null)
  const [deleting, setDeleting] = useState<CardProcessor | null>(null)

  const params = { ...list.params, is_active: active }
  const query = useQuery({
    queryKey: ['card-processors', params],
    queryFn: () => cardProcessorsApi.list(params),
    placeholderData: keepPreviousData,
  })

  const columns: Column<CardProcessor>[] = [
    {
      key: 'name',
      header: 'Procesadora',
      render: (processor) => (
        <>
          <div>{processor.name}</div>
          {processor.notes && <div className="small text-secondary text-truncate" style={{ maxWidth: '24rem' }}>{processor.notes}</div>}
        </>
      ),
    },
    {
      key: 'tax_id',
      header: 'RUC',
      className: 'text-nowrap',
      render: (processor) => processor.tax_id ?? <span className="text-secondary">—</span>,
    },
    {
      key: 'status',
      header: 'Estado',
      className: 'w-1 text-nowrap',
      render: (processor) => <StatusBadge value={processor.is_active ? 'active' : 'inactive'} map={STATUS} />,
    },
    ...(can('card-processors.update') || can('card-processors.destroy')
      ? [
          {
            key: 'actions',
            header: <span className="visually-hidden">Acciones</span>,
            className: 'w-1 text-nowrap',
            render: (processor: CardProcessor) => (
              <>
                {can('card-processors.update') && (
                  <IconButton label={`Editar ${processor.name}`} icon={IconPencil} onClick={() => setEditing(processor)} />
                )}
                {can('card-processors.destroy') && (
                  <IconButton label={`Eliminar ${processor.name}`} icon={IconTrash} variant="danger" onClick={() => setDeleting(processor)} />
                )}
              </>
            ),
          },
        ]
      : []),
  ]

  return (
    <>
      <PageHeader
        pretitle="Caja"
        title="Procesadoras de tarjeta"
        actions={
          can('card-processors.store') && (
            <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>
              <IconPlus size={18} className="me-1" aria-hidden="true" />
              Nueva procesadora
            </button>
          )
        }
      />
      <PageBody>
        <DataTable
          columns={columns}
          rows={query.data?.items}
          rowKey={(processor) => processor.id}
          isLoading={query.isFetching}
          error={query.error}
          onRetry={() => void query.refetch()}
          pagination={query.data?.pagination}
          onPageChange={list.setPage}
          emptyMessage="No hay procesadoras registradas."
          search={{ value: list.searchInput, onChange: list.setSearchInput, placeholder: 'Nombre o RUC…' }}
          toolbar={
            <select
              className="form-select form-select-sm w-auto"
              aria-label="Filtrar por estado"
              value={active}
              onChange={(event) => {
                setActive(event.target.value)
                list.setPage(1)
              }}
            >
              <option value="">Todas</option>
              <option value="1">Activas</option>
              <option value="0">Inactivas</option>
            </select>
          }
        />
        <div className="small text-secondary mt-2">
          Son las que liquidan los cobros con tarjeta. Una procesadora inactiva sigue visible en sus liquidaciones, pero
          no se elige en liquidaciones nuevas; con liquidaciones registradas no se puede eliminar.
        </div>
      </PageBody>
      {editing && <CardProcessorFormModal processor={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
      {deleting && (
        <DeleteDialog
          title="Eliminar procesadora"
          message={
            <>
              ¿Eliminar la procesadora <strong>{deleting.name}</strong>? Si ya no se usa pero conviene conservarla,
              desactívela.
            </>
          }
          onDelete={() => cardProcessorsApi.remove(deleting.id)}
          invalidate={[['card-processors']]}
          successMessage="Procesadora eliminada."
          onClose={() => setDeleting(null)}
        />
      )}
    </>
  )
}

export function CardProcessorFormModal({ processor, onClose }: { processor: CardProcessor | null; onClose: () => void }) {
  const [name, setName] = useState(processor?.name ?? '')
  const [taxId, setTaxId] = useState(processor?.tax_id ?? '')
  const [isActive, setIsActive] = useState(processor?.is_active ?? true)
  const [notes, setNotes] = useState(processor?.notes ?? '')

  const mutation = useApiMutation(
    () => {
      const body = cardProcessorInput({ name, taxId, isActive, notes })
      return processor ? cardProcessorsApi.update(processor.id, body) : cardProcessorsApi.create(body)
    },
    {
      invalidate: [['card-processors']],
      successMessage: processor ? 'Procesadora actualizada.' : 'Procesadora registrada.',
      onSuccess: onClose,
    },
  )
  const errors = validationErrors(mutation.error)

  return (
    <FormModal
      title={processor ? `Procesadora ${processor.name}` : 'Nueva procesadora'}
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
    >
      <TextField
        label="Nombre"
        name="name"
        required
        maxLength={100}
        autoFocus
        value={name}
        onChange={(event) => setName(event.target.value)}
        errors={errors}
      />
      <TextField
        label="RUC"
        name="tax_id"
        maxLength={20}
        value={taxId}
        onChange={(event) => setTaxId(event.target.value)}
        errors={errors}
        hint="Opcional. Con el dígito verificador, por ejemplo 80012345-0."
      />
      <TextareaField label="Notas" name="notes" rows={2} maxLength={1000} value={notes} onChange={(event) => setNotes(event.target.value)} errors={errors} />
      <SwitchField label="Activa" name="is_active" checked={isActive} onChange={setIsActive} errors={errors} />
    </FormModal>
  )
}
