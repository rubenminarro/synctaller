import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { establishmentsApi, type Establishment } from '@/features/invoice-stamps/api'
import { EstablishmentsCard } from '@/features/invoice-stamps/EstablishmentsCard'

const permissions = { list: [] as string[] }
vi.mock('@/features/auth/useAuth', () => ({
  useAuth: () => ({ can: (permission: string) => permissions.list.includes(permission), user: { id: 1 } }),
}))

const branch: Establishment = {
  id: 4,
  code: '002',
  name: 'Sucursal San Lorenzo',
  address: 'Ruta 2 Km 15',
  city: 'San Lorenzo',
  created_at: '2026-12-16T10:00:00-03:00',
  updated_at: '2026-12-16T10:00:00-03:00',
}

function renderCard(establishments: Establishment[]) {
  vi.spyOn(establishmentsApi, 'list').mockResolvedValue(establishments)
  const create = vi.spyOn(establishmentsApi, 'create').mockResolvedValue(branch)
  const update = vi.spyOn(establishmentsApi, 'update').mockResolvedValue(branch)

  render(
    <QueryClientProvider client={new QueryClient()}>
      <EstablishmentsCard />
    </QueryClientProvider>,
  )

  return { create, update }
}

describe('EstablishmentsCard (FAC-08)', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    permissions.list = ['invoice-stamps.index', 'invoice-stamps.store', 'invoice-stamps.update']
  })

  it('lista los establecimientos registrados', async () => {
    renderCard([branch])

    const row = (await screen.findByText('Ruta 2 Km 15')).closest('tr') as HTMLElement
    expect(within(row).getByText('002')).toBeInTheDocument()
    expect(within(row).getByText('Sucursal San Lorenzo')).toBeInTheDocument()
    expect(within(row).getByText('San Lorenzo')).toBeInTheDocument()
  })

  it('el alta envía el código y los vacíos en null', async () => {
    const { create } = renderCard([])
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Nuevo establecimiento' }))
    await user.type(screen.getByLabelText(/Código/), '003')
    await user.type(screen.getByLabelText(/Dirección/), '  Mcal. López 900 ')
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(create).toHaveBeenCalledWith({ code: '003', name: null, address: 'Mcal. López 900', city: null })
  })

  it('la edición no envía el código', async () => {
    const { update } = renderCard([branch])
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Editar establecimiento 002' }))
    expect(screen.queryByLabelText(/Código/)).not.toBeInTheDocument()

    const city = screen.getByLabelText(/Ciudad/)
    await user.clear(city)
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(update).toHaveBeenCalledWith(4, { name: 'Sucursal San Lorenzo', address: 'Ruta 2 Km 15', city: null })
  })

  it('sin permiso de alta ni edición solo muestra la lista', async () => {
    permissions.list = ['invoice-stamps.index']
    renderCard([branch])

    await screen.findByText('Ruta 2 Km 15')
    expect(screen.queryByRole('button', { name: 'Nuevo establecimiento' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Editar establecimiento 002' })).not.toBeInTheDocument()
  })
})
