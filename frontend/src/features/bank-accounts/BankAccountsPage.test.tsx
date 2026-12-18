import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { bankAccountsApi, type BankAccount } from '@/features/bank-accounts/api'
import { BankAccountsPage } from '@/features/bank-accounts/BankAccountsPage'
import { bankAccountInput } from '@/features/bank-accounts/bankAccountInput'
import { ApiError } from '@/services/api'

const permissions = { list: [] as string[] }
vi.mock('@/features/auth/useAuth', () => ({
  useAuth: () => ({ can: (permission: string) => permissions.list.includes(permission), user: { id: 1 } }),
}))

const itau: BankAccount = {
  id: 3,
  name: 'Itaú corriente',
  bank_name: 'Banco Itaú',
  account_type: 'checking',
  account_number: '700-123456',
  holder_name: null,
  is_active: true,
  notes: 'Cobros con tarjeta',
  created_at: '2026-12-18T10:00:00-03:00',
  updated_at: '2026-12-18T10:00:00-03:00',
}

function renderPage(accounts: BankAccount[]) {
  const list = vi
    .spyOn(bankAccountsApi, 'list')
    .mockResolvedValue({ items: accounts, pagination: { total: accounts.length, perPage: 10, currentPage: 1, lastPage: 1 } })
  const create = vi.spyOn(bankAccountsApi, 'create').mockResolvedValue(itau)
  const update = vi.spyOn(bankAccountsApi, 'update').mockResolvedValue(itau)

  render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <BankAccountsPage />
    </QueryClientProvider>,
  )

  return { list, create, update }
}

describe('bankAccountInput (CON-01)', () => {
  it('recorta los textos y manda los opcionales vacíos en null', () => {
    expect(
      bankAccountInput({
        name: ' Itaú corriente ',
        bankName: ' Banco Itaú',
        accountType: 'savings',
        accountNumber: ' 700-1 ',
        holderName: '   ',
        isActive: false,
        notes: '',
      }),
    ).toEqual({
      name: 'Itaú corriente',
      bank_name: 'Banco Itaú',
      account_type: 'savings',
      account_number: '700-1',
      holder_name: null,
      is_active: false,
      notes: null,
    })
  })
})

describe('BankAccountsPage (CON-01)', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    permissions.list = ['bank-accounts.index', 'bank-accounts.store', 'bank-accounts.update', 'bank-accounts.destroy']
  })

  it('lista las cuentas con su tipo, titular y estado', async () => {
    renderPage([itau, { ...itau, id: 4, name: 'Continental ahorro', account_type: 'savings', holder_name: 'Juan Pérez', is_active: false }])

    const row = (await screen.findByText('Itaú corriente')).closest('tr') as HTMLElement
    expect(within(row).getByText('Cuenta corriente')).toBeInTheDocument()
    expect(within(row).getByText('El taller')).toBeInTheDocument()
    expect(within(row).getByText('Activa')).toBeInTheDocument()

    const other = screen.getByText('Continental ahorro').closest('tr') as HTMLElement
    expect(within(other).getByText('Caja de ahorro')).toBeInTheDocument()
    expect(within(other).getByText('Juan Pérez')).toBeInTheDocument()
    expect(within(other).getByText('Inactiva')).toBeInTheDocument()
  })

  it('el filtro de estado se manda a la API', async () => {
    const { list } = renderPage([itau])
    const user = userEvent.setup()

    await screen.findByText('Itaú corriente')
    await user.selectOptions(screen.getByLabelText('Filtrar por estado'), '0')

    expect(list).toHaveBeenLastCalledWith(expect.objectContaining({ is_active: '0', page: 1 }))
  })

  it('el alta envía los datos del formulario', async () => {
    const { create } = renderPage([])
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Nueva cuenta' }))
    const dialog = within(screen.getByRole('dialog'))
    await user.type(dialog.getByLabelText(/Nombre/), 'Itaú corriente')
    await user.type(dialog.getByLabelText(/Banco/), 'Banco Itaú')
    await user.selectOptions(dialog.getByLabelText(/Tipo/), 'savings')
    await user.type(dialog.getByLabelText(/Número de cuenta/), '700-123456')
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(create).toHaveBeenCalledWith({
      name: 'Itaú corriente',
      bank_name: 'Banco Itaú',
      account_type: 'savings',
      account_number: '700-123456',
      holder_name: null,
      is_active: true,
      notes: null,
    })
  })

  it('la edición parte de los datos actuales y muestra los errores por campo', async () => {
    const { update } = renderPage([itau])
    update.mockRejectedValueOnce(
      new ApiError('Datos inválidos.', 422, 'VALIDATION_ERROR', { account_number: ['El número de cuenta solo admite letras, números, guiones y puntos.'] }),
    )
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Editar Itaú corriente' }))
    expect(screen.getByLabelText(/Número de cuenta/)).toHaveValue('700-123456')

    await user.click(screen.getByLabelText('Activa'))
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(update).toHaveBeenCalledWith(3, expect.objectContaining({ is_active: false, notes: 'Cobros con tarjeta', holder_name: null }))
    expect(await screen.findByText('El número de cuenta solo admite letras, números, guiones y puntos.')).toBeInTheDocument()
  })

  it('el cajero solo consulta', async () => {
    permissions.list = ['bank-accounts.index']
    renderPage([itau])

    expect(await screen.findByText('Itaú corriente')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Nueva cuenta' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Editar Itaú corriente' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Eliminar Itaú corriente' })).not.toBeInTheDocument()
  })
})
