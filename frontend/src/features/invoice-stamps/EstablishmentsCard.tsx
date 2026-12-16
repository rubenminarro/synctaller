import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { IconPencil, IconPlus } from '@tabler/icons-react'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { FormModal } from '@/components/ui/FormModal'
import { IconButton } from '@/components/ui/IconButton'
import { TextField } from '@/components/ui/FormField'
import { useAuth } from '@/features/auth/useAuth'
import { establishmentsApi, type Establishment } from '@/features/invoice-stamps/api'
import { nullIfEmpty } from '@/lib/forms'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

/**
 * Establecimientos con dirección propia (FAC-08): la factura emitida desde uno de ellos muestra su dirección. La casa
 * matriz no se registra: usa el domicilio de la configuración del taller.
 */
export function EstablishmentsCard() {
  const { can } = useAuth()
  const [editing, setEditing] = useState<Establishment | 'new' | null>(null)
  const query = useQuery({ queryKey: ['establishments'], queryFn: establishmentsApi.list })

  const columns: Column<Establishment>[] = [
    { key: 'code', header: 'Código', className: 'w-1 text-nowrap', render: (establishment) => establishment.code },
    { key: 'name', header: 'Nombre', render: (establishment) => establishment.name ?? <span className="text-secondary">—</span> },
    { key: 'address', header: 'Dirección', render: (establishment) => establishment.address },
    { key: 'city', header: 'Ciudad', render: (establishment) => establishment.city ?? <span className="text-secondary">—</span> },
    ...(can('invoice-stamps.update')
      ? [
          {
            key: 'actions',
            header: <span className="visually-hidden">Acciones</span>,
            className: 'w-1 text-nowrap',
            render: (establishment: Establishment) => (
              <IconButton label={`Editar establecimiento ${establishment.code}`} icon={IconPencil} onClick={() => setEditing(establishment)} />
            ),
          },
        ]
      : []),
  ]

  return (
    <div className="mb-3">
      <DataTable
        title="Establecimientos"
        columns={columns}
        rows={query.data}
        rowKey={(establishment) => establishment.id}
        isLoading={query.isFetching}
        error={query.error}
        onRetry={() => void query.refetch()}
        emptyMessage="No hay establecimientos registrados: las facturas muestran solo el domicilio principal del taller."
        toolbar={
          can('invoice-stamps.store') && (
            <button type="button" className="btn btn-outline-primary btn-sm" onClick={() => setEditing('new')}>
              <IconPlus size={16} className="me-1" aria-hidden="true" />
              Nuevo establecimiento
            </button>
          )
        }
      />
      <div className="small text-secondary mt-2">
        Registre solo los establecimientos con una dirección distinta del domicilio principal (la casa matriz no se
        registra): la factura emitida con un timbrado de ese establecimiento muestra su dirección. Un cambio posterior no
        altera las facturas ya emitidas.
      </div>
      {editing && <EstablishmentModal establishment={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
    </div>
  )
}

function EstablishmentModal({ establishment, onClose }: { establishment: Establishment | null; onClose: () => void }) {
  const [form, setForm] = useState({
    code: establishment?.code ?? '',
    name: establishment?.name ?? '',
    address: establishment?.address ?? '',
    city: establishment?.city ?? '',
  })
  const set = (field: keyof typeof form) => (event: { target: { value: string } }) => setForm({ ...form, [field]: event.target.value })

  const body = { name: nullIfEmpty(form.name), address: form.address.trim(), city: nullIfEmpty(form.city) }
  const mutation = useApiMutation(
    () => (establishment ? establishmentsApi.update(establishment.id, body) : establishmentsApi.create({ code: form.code.trim(), ...body })),
    {
      invalidate: [['establishments'], ['invoice-stamps']],
      successMessage: establishment ? 'Establecimiento actualizado.' : 'Establecimiento registrado.',
      onSuccess: onClose,
    },
  )
  const errors = validationErrors(mutation.error)

  return (
    <FormModal
      title={establishment ? `Establecimiento ${establishment.code}` : 'Nuevo establecimiento'}
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
    >
      {establishment ? (
        <p className="text-secondary">El código no se puede cambiar.</p>
      ) : (
        <TextField
          label="Código"
          name="code"
          required
          inputMode="numeric"
          maxLength={3}
          autoFocus
          value={form.code}
          onChange={set('code')}
          errors={errors}
          hint="3 dígitos, el mismo del timbrado (por ejemplo 002)."
        />
      )}
      <TextField label="Nombre" name="name" maxLength={120} value={form.name} onChange={set('name')} errors={errors} hint="Opcional: solo para identificarlo en el sistema." />
      <TextField label="Dirección" name="address" required maxLength={255} value={form.address} onChange={set('address')} errors={errors} />
      <TextField label="Ciudad" name="city" maxLength={120} value={form.city} onChange={set('city')} errors={errors} />
    </FormModal>
  )
}
