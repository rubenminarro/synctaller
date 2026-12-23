import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { EMPTY_COLLECTION_ACTION, agendaParams, collectionActionInput, collectionsApi, type CollectionAction } from '@/features/collections/api'
import { EditCollectionActionModal, RegisterCollectionActionModal } from '@/features/collections/CollectionActionForms'
import { todayInput } from '@/lib/format'

let permissions: string[] = []
vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: (permission: string) => permissions.includes(permission) }) }))

function renderWithQuery(ui: React.ReactElement) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={queryClient}>{ui}</QueryClientProvider>)
}

function action(overrides: Partial<CollectionAction> = {}): CollectionAction {
  return {
    id: 7,
    client: { id: 5, display_name: 'Ana Gómez', document_number: '1234567', phone: '0981' },
    invoice: null,
    contacted_at: '2026-12-16T10:00:00-03:00',
    channel: { value: 'phone', label: 'Llamada' },
    result: { value: 'promise', label: 'Promesa de pago' },
    contact_name: 'Ana',
    notes: 'Paga el viernes',
    promised_amount: '50000.00',
    promised_date: '2026-12-19',
    promise_paid: '0.00',
    promise_status: { value: 'pending', label: 'Pendiente' },
    next_contact_date: '2026-12-20',
    assigned_to: { id: 3, name: 'Test Cajero' },
    follow_up_status: { value: 'pending', label: 'Pendiente' },
    follow_up_done_at: null,
    follow_up_done_by: null,
    created_by: { id: 3, name: 'Test Cajero' },
    created_at: '2026-12-16T10:00:00-03:00',
    updated_at: '2026-12-16T10:00:00-03:00',
    ...overrides,
  }
}

describe('collectionActionInput', () => {
  it('sends the promise only with that result and the assignee only with a next contact', () => {
    expect(
      collectionActionInput(5, { ...EMPTY_COLLECTION_ACTION, promised_amount: '1000', promised_date: '2026-12-20', assigned_to: '3', notes: '  ' }),
    ).toEqual({ client_id: 5, channel: 'phone', result: 'contacted', contact_name: null, notes: null })

    expect(
      collectionActionInput(5, {
        ...EMPTY_COLLECTION_ACTION,
        result: 'promise',
        invoice_id: '8',
        contacted_at: '2026-12-16T09:30',
        promised_amount: '150000',
        promised_date: '2026-12-20',
        next_contact_date: '2026-12-21',
        assigned_to: '3',
        contact_name: ' Juan ',
      }),
    ).toEqual({
      client_id: 5,
      invoice_id: 8,
      contacted_at: '2026-12-16 09:30',
      channel: 'phone',
      result: 'promise',
      contact_name: 'Juan',
      notes: null,
      promised_amount: 150000,
      promised_date: '2026-12-20',
      next_contact_date: '2026-12-21',
      assigned_to: 3,
    })
  })

  it('builds the agenda for the user or for everyone, until today', () => {
    expect(agendaParams(true, 3, 2)).toEqual({ follow_up_until: todayInput(), assigned_to: 3, page: 2, per_page: 10 })
    expect(agendaParams(false, 3, 1)).toEqual({ follow_up_until: todayInput(), page: 1, per_page: 10 })
  })
})

describe('RegisterCollectionActionModal', () => {
  beforeEach(() => {
    permissions = []
    vi.restoreAllMocks()
    vi.spyOn(collectionsApi, 'assignees').mockResolvedValue([{ id: 3, name: 'Test Cajero' }])
  })

  it('shows the promise fields with a promise and the assignee with a next contact', async () => {
    const user = userEvent.setup()
    const create = vi.spyOn(collectionsApi, 'create').mockResolvedValue(action())
    const onClose = vi.fn()
    renderWithQuery(<RegisterCollectionActionModal client={{ id: 5, name: 'Ana Gómez' }} onClose={onClose} />)

    // Sin permiso de facturas no se ofrece el selector; sin promesa ni próximo contacto, tampoco sus campos.
    expect(screen.queryByLabelText('Factura')).not.toBeInTheDocument()
    expect(screen.queryByLabelText(/Importe prometido/)).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Responsable del seguimiento')).not.toBeInTheDocument()

    await user.selectOptions(screen.getByLabelText(/Resultado/), 'promise')
    await user.type(screen.getByLabelText(/Importe prometido/), '80000')
    await user.type(screen.getByLabelText(/Fecha prometida/), '2026-12-30')
    await user.type(screen.getByLabelText('Próximo contacto'), '2026-12-31')
    await user.selectOptions(await screen.findByLabelText('Responsable del seguimiento'), await screen.findByRole('option', { name: 'Test Cajero' }))
    await user.click(screen.getByRole('button', { name: 'Registrar' }))

    await waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(create).toHaveBeenCalledWith({
      client_id: 5,
      channel: 'phone',
      result: 'promise',
      contact_name: null,
      notes: null,
      promised_amount: 80000,
      promised_date: '2026-12-30',
      next_contact_date: '2026-12-31',
      assigned_to: 3,
    })
  })

  it('suggests the insurer contacts and sends the typed name (ASE-02)', async () => {
    const user = userEvent.setup()
    const create = vi.spyOn(collectionsApi, 'create').mockResolvedValue(action())
    renderWithQuery(<RegisterCollectionActionModal client={{ id: 12, name: 'Seguros del Sur S.A.' }} contacts={['Marta', 'Luis']} onClose={vi.fn()} />)

    const input = screen.getByLabelText('Persona contactada')
    const list = document.getElementById(input.getAttribute('list') ?? '')
    expect([...(list?.querySelectorAll('option') ?? [])].map((option) => option.getAttribute('value'))).toEqual(['Marta', 'Luis'])

    await user.type(input, 'Marta')
    await user.click(screen.getByRole('button', { name: 'Registrar' }))

    await waitFor(() => expect(create).toHaveBeenCalledWith(expect.objectContaining({ client_id: 12, contact_name: 'Marta' })))
  })
})

describe('EditCollectionActionModal', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.spyOn(collectionsApi, 'assignees').mockResolvedValue([{ id: 3, name: 'Test Cajero' }])
  })

  it('clears the follow-up with an empty next contact', async () => {
    const user = userEvent.setup()
    const update = vi.spyOn(collectionsApi, 'update').mockResolvedValue(action())
    const onClose = vi.fn()
    renderWithQuery(<EditCollectionActionModal action={action()} onClose={onClose} />)

    await user.clear(screen.getByLabelText('Próximo contacto'))
    expect(screen.queryByLabelText('Responsable del seguimiento')).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    await waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(update).toHaveBeenCalledWith(7, { contact_name: 'Ana', notes: 'Paga el viernes', next_contact_date: null })
  })

  it('does not offer the follow-up once it is done', async () => {
    const user = userEvent.setup()
    const update = vi.spyOn(collectionsApi, 'update').mockResolvedValue(action())
    renderWithQuery(<EditCollectionActionModal action={action({ follow_up_status: { value: 'done', label: 'Hecho' } })} onClose={vi.fn()} />)

    expect(screen.queryByLabelText('Próximo contacto')).not.toBeInTheDocument()
    expect(screen.getByText(/El seguimiento ya está hecho/)).toBeInTheDocument()
    await user.clear(screen.getByLabelText('Notas'))
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    await waitFor(() => expect(update).toHaveBeenCalledWith(7, { contact_name: 'Ana', notes: null }))
  })
})
