import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { IconPencil, IconPlus, IconTrash } from '@tabler/icons-react'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { DeleteDialog } from '@/components/ui/DeleteDialog'
import { FormField, SwitchField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { IconButton } from '@/components/ui/IconButton'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { StatusBadge, type StatusMap } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { cashRegistersApi, type CashRegister } from '@/features/cash-registers/api'
import { CASH_SESSION_STATUS } from '@/features/cash-sessions/api'
import { formatDateTime } from '@/lib/format'
import { usersApi } from '@/features/users/api'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

const STATUS: StatusMap = {
  active: { label: 'Activa', color: 'green' },
  inactive: { label: 'Inactiva', color: 'secondary' },
}

/**
 * Cajas o puestos de cobro y sus usuarios autorizados (COB-01). Operar una caja exige el permiso y figurar entre sus
 * autorizados, también para el administrador. Configurarlas es solo del administrador; el cajero las consulta.
 */
export function CashRegistersPage() {
  const { can } = useAuth()
  const [editing, setEditing] = useState<CashRegister | 'new' | null>(null)
  const [deleting, setDeleting] = useState<CashRegister | null>(null)
  const query = useQuery({ queryKey: ['cash-registers'], queryFn: cashRegistersApi.list })

  const columns: Column<CashRegister>[] = [
    { key: 'name', header: 'Caja', render: (register) => register.name },
    {
      key: 'status',
      header: 'Estado',
      className: 'w-1 text-nowrap',
      render: (register) => <StatusBadge value={register.is_active ? 'active' : 'inactive'} map={STATUS} />,
    },
    {
      key: 'session',
      header: 'Sesión',
      render: (register) =>
        register.current_session ? (
          <>
            <StatusBadge value={register.current_session.status.value} map={CASH_SESSION_STATUS} />
            <div className="small text-secondary">
              {register.current_session.opened_by?.name ?? '—'} · {formatDateTime(register.current_session.opened_at)}
            </div>
          </>
        ) : (
          <span className="text-secondary">Cerrada</span>
        ),
    },
    {
      key: 'users',
      header: 'Usuarios autorizados',
      render: (register) =>
        register.users.length > 0 ? (
          register.users.map((user) => user.full_name).join(', ')
        ) : (
          <span className="text-secondary">Ninguno: nadie puede operarla</span>
        ),
    },
    ...(can('cash-registers.update') || can('cash-registers.destroy')
      ? [
          {
            key: 'actions',
            header: <span className="visually-hidden">Acciones</span>,
            className: 'w-1 text-nowrap',
            render: (register: CashRegister) => (
              <>
                {can('cash-registers.update') && (
                  <IconButton label={`Editar ${register.name}`} icon={IconPencil} onClick={() => setEditing(register)} />
                )}
                {can('cash-registers.destroy') && (
                  <IconButton label={`Eliminar ${register.name}`} icon={IconTrash} variant="danger" onClick={() => setDeleting(register)} />
                )}
              </>
            ),
          },
        ]
      : []),
  ]

  return (
    <>
      <PageHeader pretitle="Caja" title="Cajas" />
      <PageBody>
        <DataTable
          title="Cajas o puestos de cobro"
          columns={columns}
          rows={query.data}
          rowKey={(register) => register.id}
          isLoading={query.isFetching}
          error={query.error}
          onRetry={() => void query.refetch()}
          emptyMessage="No hay cajas registradas."
          toolbar={
            can('cash-registers.store') && (
              <button type="button" className="btn btn-primary btn-sm" onClick={() => setEditing('new')}>
                <IconPlus size={16} className="me-1" aria-hidden="true" />
                Nueva caja
              </button>
            )
          }
        />
        <div className="small text-secondary mt-2">
          Para operar una caja hace falta el permiso y figurar entre sus usuarios autorizados, también para el
          administrador. Una caja inactiva no se puede abrir; con una sesión sin cerrar no se puede desactivar, y una
          caja que ya tuvo sesiones no se elimina: se desactiva.
        </div>
      </PageBody>
      {editing && <CashRegisterFormModal register={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
      {deleting && (
        <DeleteDialog
          title="Eliminar caja"
          message={
            <>
              ¿Eliminar la caja <strong>{deleting.name}</strong>? Si ya se usó, conviene desactivarla en lugar de eliminarla.
            </>
          }
          onDelete={() => cashRegistersApi.remove(deleting.id)}
          invalidate={[['cash-registers']]}
          successMessage="Caja eliminada."
          onClose={() => setDeleting(null)}
        />
      )}
    </>
  )
}

function CashRegisterFormModal({ register, onClose }: { register: CashRegister | null; onClose: () => void }) {
  const [name, setName] = useState(register?.name ?? '')
  const [isActive, setIsActive] = useState(register?.is_active ?? true)
  const [userIds, setUserIds] = useState<number[]>(register?.users.map((user) => user.id) ?? [])
  const users = useQuery({ queryKey: ['users', 'all'], queryFn: async () => (await usersApi.list({ per_page: 1000 })).items })

  const toggle = (id: number) => setUserIds((current) => (current.includes(id) ? current.filter((value) => value !== id) : [...current, id]))

  const body = { name: name.trim(), is_active: isActive, user_ids: userIds }
  const mutation = useApiMutation(() => (register ? cashRegistersApi.update(register.id, body) : cashRegistersApi.create(body)), {
    invalidate: [['cash-registers']],
    successMessage: register ? 'Caja actualizada.' : 'Caja registrada.',
    onSuccess: onClose,
  })
  const errors = validationErrors(mutation.error)
  const userErrors = Object.entries(errors)
    .filter(([field]) => field === 'user_ids' || field.startsWith('user_ids.'))
    .flatMap(([, messages]) => messages)

  return (
    <FormModal
      title={register ? `Caja ${register.name}` : 'Nueva caja'}
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
    >
      <TextField
        label="Nombre"
        name="name"
        required
        maxLength={80}
        autoFocus
        value={name}
        onChange={(event) => setName(event.target.value)}
        errors={errors}
        hint="Por ejemplo, Caja mostrador."
      />
      <SwitchField label="Activa" name="is_active" checked={isActive} onChange={setIsActive} errors={errors} />
      <FormField label="Usuarios autorizados" hint="Además, cada uno necesita el permiso de su rol para abrir, cobrar o cerrar." error={userErrors.length > 0 ? userErrors : undefined}>
        {users.isLoading && <div className="text-secondary">Cargando usuarios…</div>}
        {users.isError && <div className="text-danger">No se pudieron cargar los usuarios.</div>}
        {users.data && (
          <div className="border rounded p-2" style={{ maxHeight: '16rem', overflowY: 'auto' }}>
            {users.data.map((user) => (
              <label key={user.id} className="form-check">
                <input type="checkbox" className="form-check-input" checked={userIds.includes(user.id)} onChange={() => toggle(user.id)} />
                <span className="form-check-label">
                  {user.first_name} {user.last_name}
                  <span className="text-secondary small ms-1">({user.roles.join(', ') || 'sin rol'})</span>
                </span>
              </label>
            ))}
          </div>
        )}
      </FormField>
    </FormModal>
  )
}
