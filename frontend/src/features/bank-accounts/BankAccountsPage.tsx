import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconPencil, IconPlus, IconTrash } from '@tabler/icons-react'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { DeleteDialog } from '@/components/ui/DeleteDialog'
import { SelectField, SwitchField, TextareaField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { IconButton } from '@/components/ui/IconButton'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { StatusBadge, type StatusMap } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import {
  BANK_ACCOUNT_TYPE_LABELS,
  bankAccountsApi,
  type BankAccount,
  type BankAccountType,
} from '@/features/bank-accounts/api'
import { bankAccountInput } from '@/features/bank-accounts/bankAccountInput'
import { useApiMutation } from '@/lib/useApiMutation'
import { useListParams } from '@/lib/useListParams'
import { validationErrors } from '@/services/api'

const STATUS: StatusMap = {
  active: { label: 'Activa', color: 'green' },
  inactive: { label: 'Inactiva', color: 'secondary' },
}

/**
 * Cuentas bancarias del taller (CON-01). Es solo el catálogo: las acreditaciones y la conciliación de la Fase 3 las
 * usarán. Configurarlas es solo del administrador; el cajero las consulta.
 */
export function BankAccountsPage() {
  const { can } = useAuth()
  const list = useListParams()
  const [active, setActive] = useState('')
  const [editing, setEditing] = useState<BankAccount | 'new' | null>(null)
  const [deleting, setDeleting] = useState<BankAccount | null>(null)

  const params = { ...list.params, is_active: active }
  const query = useQuery({
    queryKey: ['bank-accounts', params],
    queryFn: () => bankAccountsApi.list(params),
    placeholderData: keepPreviousData,
  })

  const columns: Column<BankAccount>[] = [
    {
      key: 'name',
      header: 'Cuenta',
      render: (account) => (
        <>
          <div>{account.name}</div>
          {account.notes && <div className="small text-secondary text-truncate" style={{ maxWidth: '24rem' }}>{account.notes}</div>}
        </>
      ),
    },
    { key: 'bank', header: 'Banco', render: (account) => account.bank_name },
    { key: 'type', header: 'Tipo', className: 'text-nowrap', render: (account) => BANK_ACCOUNT_TYPE_LABELS[account.account_type] },
    { key: 'number', header: 'Número', className: 'text-nowrap', render: (account) => account.account_number },
    {
      key: 'holder',
      header: 'Titular',
      render: (account) => account.holder_name ?? <span className="text-secondary">El taller</span>,
    },
    {
      key: 'status',
      header: 'Estado',
      className: 'w-1 text-nowrap',
      render: (account) => <StatusBadge value={account.is_active ? 'active' : 'inactive'} map={STATUS} />,
    },
    ...(can('bank-accounts.update') || can('bank-accounts.destroy')
      ? [
          {
            key: 'actions',
            header: <span className="visually-hidden">Acciones</span>,
            className: 'w-1 text-nowrap',
            render: (account: BankAccount) => (
              <>
                {can('bank-accounts.update') && (
                  <IconButton label={`Editar ${account.name}`} icon={IconPencil} onClick={() => setEditing(account)} />
                )}
                {can('bank-accounts.destroy') && (
                  <IconButton label={`Eliminar ${account.name}`} icon={IconTrash} variant="danger" onClick={() => setDeleting(account)} />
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
        title="Cuentas bancarias"
        actions={
          can('bank-accounts.store') && (
            <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>
              <IconPlus size={18} className="me-1" aria-hidden="true" />
              Nueva cuenta
            </button>
          )
        }
      />
      <PageBody>
        <DataTable
          columns={columns}
          rows={query.data?.items}
          rowKey={(account) => account.id}
          isLoading={query.isFetching}
          error={query.error}
          onRetry={() => void query.refetch()}
          pagination={query.data?.pagination}
          onPageChange={list.setPage}
          emptyMessage="No hay cuentas bancarias registradas."
          search={{ value: list.searchInput, onChange: list.setSearchInput, placeholder: 'Nombre, banco o número…' }}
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
          Son las cuentas del taller en las que se acreditan los cobros. El banco y el número no se pueden repetir. Una
          cuenta inactiva sigue visible en lo que ya la usa, pero no se elige en operaciones nuevas.
        </div>
      </PageBody>
      {editing && <BankAccountFormModal account={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
      {deleting && (
        <DeleteDialog
          title="Eliminar cuenta bancaria"
          message={
            <>
              ¿Eliminar la cuenta <strong>{deleting.name}</strong> ({deleting.bank_name}, {deleting.account_number})? Si ya no
              se usa pero conviene conservarla, desactívela.
            </>
          }
          onDelete={() => bankAccountsApi.remove(deleting.id)}
          invalidate={[['bank-accounts']]}
          successMessage="Cuenta bancaria eliminada."
          onClose={() => setDeleting(null)}
        />
      )}
    </>
  )
}

function BankAccountFormModal({ account, onClose }: { account: BankAccount | null; onClose: () => void }) {
  const [name, setName] = useState(account?.name ?? '')
  const [bankName, setBankName] = useState(account?.bank_name ?? '')
  const [accountType, setAccountType] = useState<BankAccountType>(account?.account_type ?? 'checking')
  const [accountNumber, setAccountNumber] = useState(account?.account_number ?? '')
  const [holderName, setHolderName] = useState(account?.holder_name ?? '')
  const [isActive, setIsActive] = useState(account?.is_active ?? true)
  const [notes, setNotes] = useState(account?.notes ?? '')

  const mutation = useApiMutation(
    () => {
      const body = bankAccountInput({ name, bankName, accountType, accountNumber, holderName, isActive, notes })
      return account ? bankAccountsApi.update(account.id, body) : bankAccountsApi.create(body)
    },
    {
      invalidate: [['bank-accounts']],
      successMessage: account ? 'Cuenta bancaria actualizada.' : 'Cuenta bancaria registrada.',
      onSuccess: onClose,
    },
  )
  const errors = validationErrors(mutation.error)

  return (
    <FormModal
      title={account ? `Cuenta ${account.name}` : 'Nueva cuenta bancaria'}
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
      size="lg"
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
        hint="Cómo se va a ver en las listas. Por ejemplo, Itaú corriente."
      />
      <div className="row">
        <div className="col-md-6">
          <TextField
            label="Banco"
            name="bank_name"
            required
            maxLength={100}
            value={bankName}
            onChange={(event) => setBankName(event.target.value)}
            errors={errors}
          />
        </div>
        <div className="col-md-6">
          <SelectField
            label="Tipo"
            name="account_type"
            required
            value={accountType}
            onChange={(event) => setAccountType(event.target.value as BankAccountType)}
            errors={errors}
          >
            {(Object.keys(BANK_ACCOUNT_TYPE_LABELS) as BankAccountType[]).map((type) => (
              <option key={type} value={type}>
                {BANK_ACCOUNT_TYPE_LABELS[type]}
              </option>
            ))}
          </SelectField>
        </div>
      </div>
      <div className="row">
        <div className="col-md-6">
          <TextField
            label="Número de cuenta"
            name="account_number"
            required
            maxLength={50}
            value={accountNumber}
            onChange={(event) => setAccountNumber(event.target.value)}
            errors={errors}
            hint="Letras, números, guiones y puntos."
          />
        </div>
        <div className="col-md-6">
          <TextField
            label="Titular"
            name="holder_name"
            maxLength={150}
            value={holderName}
            onChange={(event) => setHolderName(event.target.value)}
            errors={errors}
            hint="Vacío si la cuenta es del taller."
          />
        </div>
      </div>
      <TextareaField label="Notas" name="notes" rows={2} maxLength={1000} value={notes} onChange={(event) => setNotes(event.target.value)} errors={errors} />
      <SwitchField label="Activa" name="is_active" checked={isActive} onChange={setIsActive} errors={errors} />
    </FormModal>
  )
}
