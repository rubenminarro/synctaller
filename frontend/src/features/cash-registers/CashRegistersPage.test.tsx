import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { cashRegistersApi, type CashRegister } from '@/features/cash-registers/api'
import { CashRegistersPage } from '@/features/cash-registers/CashRegistersPage'
import { usersApi, type UserListItem } from '@/features/users/api'

const permissions = { list: [] as string[] }
vi.mock('@/features/auth/useAuth', () => ({
  useAuth: () => ({ can: (permission: string) => permissions.list.includes(permission), user: { id: 1 } }),
}))

const counter: CashRegister = {
  id: 3,
  name: 'Caja mostrador',
  is_active: true,
  users: [{ id: 7, name: 'caja1', full_name: 'Ana Caja' }],
  current_session: null,
  created_at: '2026-12-16T10:00:00-03:00',
  updated_at: '2026-12-16T10:00:00-03:00',
}

const users: UserListItem[] = [
  { id: 7, name: 'caja1', first_name: 'Ana', last_name: 'Caja', email: 'caja1@mail.com.py', roles: ['cajero'] },
  { id: 8, name: 'admin', first_name: 'Luis', last_name: 'Admin', email: 'admin@mail.com.py', roles: ['administrador'] },
]

function renderPage(registers: CashRegister[]) {
  vi.spyOn(cashRegistersApi, 'list').mockResolvedValue(registers)
  vi.spyOn(usersApi, 'list').mockResolvedValue({ items: users, pagination: { total: 2, perPage: 1000, currentPage: 1, lastPage: 1 } })
  const create = vi.spyOn(cashRegistersApi, 'create').mockResolvedValue(counter)
  const update = vi.spyOn(cashRegistersApi, 'update').mockResolvedValue(counter)

  render(
    <QueryClientProvider client={new QueryClient()}>
      <CashRegistersPage />
    </QueryClientProvider>,
  )

  return { create, update }
}

describe('CashRegistersPage (COB-01)', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    permissions.list = ['cash-registers.index', 'cash-registers.store', 'cash-registers.update', 'cash-registers.destroy']
  })

  it('lista las cajas con su estado y sus autorizados', async () => {
    renderPage([counter, { ...counter, id: 4, name: 'Caja taller', is_active: false, users: [] }])

    const row = (await screen.findByText('Caja mostrador')).closest('tr') as HTMLElement
    expect(within(row).getByText('Activa')).toBeInTheDocument()
    expect(within(row).getByText('Ana Caja')).toBeInTheDocument()

    const inactive = screen.getByText('Caja taller').closest('tr') as HTMLElement
    expect(within(inactive).getByText('Inactiva')).toBeInTheDocument()
    expect(within(inactive).getByText('Ninguno: nadie puede operarla')).toBeInTheDocument()
  })

  it('el alta envía el nombre, el estado y los autorizados elegidos', async () => {
    const { create } = renderPage([])
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Nueva caja' }))
    await user.type(screen.getByLabelText(/Nombre/), '  Caja mostrador ')
    await user.click(await screen.findByRole('checkbox', { name: /Luis Admin/ }))
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(create).toHaveBeenCalledWith({ name: 'Caja mostrador', is_active: true, user_ids: [8] })
  })

  it('la edición parte de los autorizados actuales y puede desactivar la caja', async () => {
    const { update } = renderPage([counter])
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Editar Caja mostrador' }))
    expect(await screen.findByRole('checkbox', { name: /Ana Caja/ })).toBeChecked()

    await user.click(screen.getByRole('checkbox', { name: /Ana Caja/ }))
    await user.click(screen.getByRole('checkbox', { name: /Luis Admin/ }))
    await user.click(screen.getByLabelText('Activa'))
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(update).toHaveBeenCalledWith(3, { name: 'Caja mostrador', is_active: false, user_ids: [8] })
  })

  it('el cajero solo consulta', async () => {
    permissions.list = ['cash-registers.index']
    renderPage([counter])

    expect(await screen.findByText('Caja mostrador')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Nueva caja' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Editar Caja mostrador' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Eliminar Caja mostrador' })).not.toBeInTheDocument()
  })
})
