import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { cardProcessorsApi, type CardProcessor } from '@/features/card-processors/api'
import { CardProcessorsPage } from '@/features/card-processors/CardProcessorsPage'
import { cardProcessorInput } from '@/features/card-processors/processorInput'
import { ApiError } from '@/services/api'

const permissions = { list: [] as string[] }
vi.mock('@/features/auth/useAuth', () => ({
  useAuth: () => ({ can: (permission: string) => permissions.list.includes(permission), user: { id: 1 } }),
}))

const bancard: CardProcessor = {
  id: 2,
  name: 'Bancard',
  tax_id: '80012345-0',
  is_active: true,
  notes: 'Débito y crédito',
  created_at: '2026-12-18T10:00:00-03:00',
  updated_at: '2026-12-18T10:00:00-03:00',
}

function renderPage(processors: CardProcessor[]) {
  const list = vi
    .spyOn(cardProcessorsApi, 'list')
    .mockResolvedValue({ items: processors, pagination: { total: processors.length, perPage: 10, currentPage: 1, lastPage: 1 } })
  const create = vi.spyOn(cardProcessorsApi, 'create').mockResolvedValue(bancard)
  const update = vi.spyOn(cardProcessorsApi, 'update').mockResolvedValue(bancard)

  render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <CardProcessorsPage />
    </QueryClientProvider>,
  )

  return { list, create, update }
}

describe('cardProcessorInput (CON-02b)', () => {
  it('recorta los textos y manda los opcionales vacíos en null', () => {
    expect(cardProcessorInput({ name: ' Bancard ', taxId: '  ', isActive: false, notes: '' })).toEqual({
      name: 'Bancard',
      tax_id: null,
      is_active: false,
      notes: null,
    })
  })
})

describe('CardProcessorsPage (CON-02b)', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    permissions.list = ['card-processors.index', 'card-processors.store', 'card-processors.update', 'card-processors.destroy']
  })

  it('lista las procesadoras con su RUC y estado', async () => {
    renderPage([bancard, { ...bancard, id: 3, name: 'Pagopar', tax_id: null, is_active: false }])

    const row = (await screen.findByText('Bancard')).closest('tr') as HTMLElement
    expect(within(row).getByText('80012345-0')).toBeInTheDocument()
    expect(within(row).getByText('Activa')).toBeInTheDocument()
    expect(within(screen.getByText('Pagopar').closest('tr') as HTMLElement).getByText('Inactiva')).toBeInTheDocument()
  })

  it('el alta envía los datos y muestra el error del RUC', async () => {
    const { create } = renderPage([])
    create.mockRejectedValueOnce(new ApiError('Datos inválidos.', 422, 'VALIDATION_ERROR', { tax_id: ['El dígito verificador del RUC no es correcto.'] }))
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Nueva procesadora' }))
    const dialog = within(screen.getByRole('dialog'))
    await user.type(dialog.getByLabelText(/Nombre/), 'Bancard')
    await user.type(dialog.getByLabelText(/RUC/), '80012345-7')
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(create).toHaveBeenCalledWith({ name: 'Bancard', tax_id: '80012345-7', is_active: true, notes: null })
    expect(await screen.findByText('El dígito verificador del RUC no es correcto.')).toBeInTheDocument()
  })

  it('el cajero solo consulta', async () => {
    permissions.list = ['card-processors.index']
    renderPage([bancard])

    expect(await screen.findByText('Bancard')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Nueva procesadora' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Editar Bancard' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Eliminar Bancard' })).not.toBeInTheDocument()
  })
})
