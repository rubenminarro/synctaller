import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { ReactNode } from 'react'
import { MemoryRouter } from 'react-router-dom'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { budgetsApi, type Budget } from '@/features/budgets/api'
import { InsurerSendInfo } from '@/features/budgets/BudgetLinks'
import { NewBudgetModal } from '@/features/budgets/ReceptionBudgets'
import { diagnosticsApi, type Diagnostic, type DiagnosticSummary } from '@/features/diagnostics/api'

const permissions = { list: [] as string[] }
vi.mock('@/features/auth/useAuth', () => ({
  useAuth: () => ({ can: (permission: string) => permissions.list.includes(permission), user: { id: 1 } }),
}))

const approved = { id: 5, code: 'BUD-000005', status: 'approved', kind: { value: 'initial', label: 'Inicial' } } as Budget

function wrap(children: ReactNode) {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
      <MemoryRouter>{children}</MemoryRouter>
    </QueryClientProvider>,
  )
}

function mockDiagnostics() {
  vi.spyOn(diagnosticsApi, 'list').mockResolvedValue({
    items: [{ id: 3, status: 'completed' } as DiagnosticSummary, { id: 4, status: 'cancelled' } as DiagnosticSummary],
    pagination: { total: 2, perPage: 50, currentPage: 1, lastPage: 1 },
  })
  return vi.spyOn(diagnosticsApi, 'show').mockResolvedValue({
    id: 3,
    items: [{ id: 31, diagnostic_id: 3, title: 'Larguero doblado' }],
  } as Diagnostic)
}

describe('NewBudgetModal: tipo y daño del diagnóstico (SIN-01)', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    permissions.list = ['diagnostics.index', 'diagnostics.show']
  })

  it('sin elegir nada crea un presupuesto inicial', async () => {
    const user = userEvent.setup()
    vi.spyOn(budgetsApi, 'list').mockResolvedValue({ items: [approved], pagination: { total: 1, perPage: 50, currentPage: 1, lastPage: 1 } })
    mockDiagnostics()
    const create = vi.spyOn(budgetsApi, 'create').mockResolvedValue(approved)
    wrap(<NewBudgetModal reception={{ id: 9 }} onClose={() => {}} onCreated={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Crear' }))

    expect(create).toHaveBeenCalledWith(9, { notes: null, parent_budget_id: null, diagnostic_item_ids: [] })
  })

  it('complementario de un inicial aprobado, con el daño del diagnóstico (sin los cancelados)', async () => {
    const user = userEvent.setup()
    const list = vi.spyOn(budgetsApi, 'list').mockResolvedValue({ items: [approved], pagination: { total: 1, perPage: 50, currentPage: 1, lastPage: 1 } })
    const show = mockDiagnostics()
    const create = vi.spyOn(budgetsApi, 'create').mockResolvedValue(approved)
    wrap(<NewBudgetModal reception={{ id: 9 }} onClose={() => {}} onCreated={() => {}} />)

    await user.selectOptions(await screen.findByLabelText('Tipo'), 'Complementario de BUD-000005')
    await user.click(await screen.findByLabelText(/Larguero doblado/))
    await user.click(screen.getByRole('button', { name: 'Crear' }))

    expect(list).toHaveBeenCalledWith({ reception_id: 9, kind: 'initial', status: 'approved', per_page: 50 })
    expect(show).toHaveBeenCalledTimes(1)
    expect(create).toHaveBeenCalledWith(9, { notes: null, parent_budget_id: 5, diagnostic_item_ids: [31] })
  })

  it('sin iniciales aprobados ni permiso de diagnósticos solo pide las notas', async () => {
    permissions.list = []
    vi.spyOn(budgetsApi, 'list').mockResolvedValue({ items: [], pagination: { total: 0, perPage: 50, currentPage: 1, lastPage: 1 } })
    const list = vi.spyOn(diagnosticsApi, 'list')
    wrap(<NewBudgetModal reception={{ id: 9 }} onClose={() => {}} onCreated={() => {}} />)

    expect(await screen.findByLabelText('Notas')).toBeInTheDocument()
    expect(screen.queryByLabelText('Tipo')).not.toBeInTheDocument()
    expect(screen.queryByText('Daño del diagnóstico que lo motiva')).not.toBeInTheDocument()
    expect(list).not.toHaveBeenCalled()
  })
})

describe('InsurerSendInfo: envío a la aseguradora (SIN-01)', () => {
  const sent = {
    id: 7,
    code: 'BUD-000007',
    status: 'sent',
    items: [{ responsibility: { value: 'insurer', label: 'Aseguradora' } }],
    insurer_sent_at: null,
    insurer_sent_channel: null,
    insurer_authorization: null,
  } as unknown as Budget

  beforeEach(() => {
    vi.restoreAllMocks()
    permissions.list = ['insurer-authorizations.store']
  })

  it('registra la fecha y el medio', async () => {
    const user = userEvent.setup()
    const register = vi.spyOn(budgetsApi, 'insurerSent').mockResolvedValue(sent)
    wrap(<InsurerSendInfo budget={sent} hasOpenClaim />)

    expect(screen.getByText('sin dato')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Registrar envío' }))
    const date = screen.getByLabelText(/Fecha de envío/)
    await user.clear(date)
    await user.type(date, '2026-12-15')
    await user.selectOptions(screen.getByLabelText('Medio'), 'Email')
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(register).toHaveBeenCalledWith(7, { sent_at: '2026-12-15', channel: 'email' })
  })

  it('no ofrece corregir con una autorización registrada, ni registrar sin permiso o sin siniestro abierto', () => {
    const locked = { ...sent, insurer_sent_at: '2026-12-15', insurer_authorization: { id: 1 } } as unknown as Budget
    const { unmount } = wrap(<InsurerSendInfo budget={locked} hasOpenClaim />)
    expect(screen.queryByRole('button', { name: 'Corregir' })).not.toBeInTheDocument()
    unmount()

    wrap(<InsurerSendInfo budget={sent} hasOpenClaim={false} />)
    expect(screen.queryByRole('button', { name: 'Registrar envío' })).not.toBeInTheDocument()
  })
})
