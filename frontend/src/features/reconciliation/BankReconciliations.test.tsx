import { QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { bankAccountsApi, type BankAccount } from '@/features/bank-accounts/api'
import {
  bankReconciliationsApi,
  type BankReconciliation,
  type BankReconciliationDetail,
  type CandidateMovement,
} from '@/features/reconciliation/api'
import { BankReconciliationDetailPage } from '@/features/reconciliation/BankReconciliationDetailPage'
import { BankReconciliationsPage } from '@/features/reconciliation/BankReconciliationsPage'
import { queryClient } from '@/lib/queryClient'
import { toast } from '@/lib/toast'
import { ApiError } from '@/services/api'

const permissions = { list: [] as string[] }
vi.mock('@/features/auth/useAuth', () => ({
  useAuth: () => ({ can: (permission: string) => permissions.list.includes(permission), user: { id: 1 } }),
}))

const account: BankAccount = {
  id: 3,
  name: 'Itaú corriente',
  bank_name: 'Banco Itaú',
  account_type: 'checking',
  account_number: '700-123456',
  holder_name: null,
  is_active: true,
  notes: null,
  created_at: '2026-12-01T10:00:00-03:00',
  updated_at: '2026-12-01T10:00:00-03:00',
}

const reconciliation: BankReconciliation = {
  id: 4,
  status: { value: 'open', label: 'Abierta' },
  bank_account: { id: 3, name: 'Itaú corriente', bank_name: 'Banco Itaú', account_number: '700-123456', is_active: true },
  period_start: '2026-12-01',
  period_end: '2026-12-15',
  statement_reference: 'Hoja 12',
  notes: null,
  totals: {
    reconciled_amount: '98500.00',
    reconciled_count: 1,
    unreconciled_amount: '50000.00',
    unreconciled_count: 1,
    unregistered_amount: '20000.00',
    statement_credits_total: '118500.00',
  },
  created_by: { id: 2, name: 'Ana Caja' },
  created_at: '2026-12-16T09:00:00-03:00',
  closed_at: null,
  closed_by: null,
  cancelled_at: null,
  cancelled_by: null,
  cancellation_reason: null,
  cancellation_reason_code: null,
}

const detail: BankReconciliationDetail = {
  ...reconciliation,
  items: [],
  unregistered_lines: [
    { id: 8, statement_date: '2026-12-10', amount: '20000.00', description: 'Depósito sin identificar', created_by: null, created_at: '2026-12-16T09:10:00-03:00' },
  ],
  documents: [],
}

const marked: CandidateMovement = {
  key: 'payment_settlement:11',
  type: 'payment_settlement',
  type_label: 'Transferencia',
  id: 11,
  code: null,
  reference: 'OP-11',
  payer: 'Juan Pérez',
  payment_batch_id: null,
  credited_on: '2026-11-28',
  amount: '98500.00',
  is_carried_over: true,
  item: { id: 21, statement_date: null },
}

const pending: CandidateMovement = {
  key: 'payment_batch_settlement:5',
  type: 'payment_batch_settlement',
  type_label: 'Lote de pago',
  id: 5,
  code: 'LOT-000005',
  reference: 'TR-5',
  payer: 'Aseguradora Sur',
  payment_batch_id: 2,
  credited_on: '2026-12-12',
  amount: '50000.00',
  is_carried_over: false,
  item: null,
}

const page = <T,>(items: T[]) => ({
  items,
  pagination: { total: items.length, perPage: 50, currentPage: 1, lastPage: 1 },
})

function renderDetail(data: BankReconciliationDetail = detail) {
  vi.spyOn(bankReconciliationsApi, 'show').mockResolvedValue(data)
  vi.spyOn(bankReconciliationsApi, 'movements').mockResolvedValue(page([marked, pending]))

  render(
    <MemoryRouter initialEntries={['/bank-reconciliations/4']}>
      <QueryClientProvider client={queryClient}>
        <Routes>
          <Route path="/bank-reconciliations/:id" element={<BankReconciliationDetailPage />} />
        </Routes>
      </QueryClientProvider>
    </MemoryRouter>,
  )
}

describe('BankReconciliationDetailPage (CON-04)', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    queryClient.clear()
    permissions.list = ['bank-reconciliations.index', 'bank-reconciliations.store']
  })

  it('muestra los totales del backend, el arrastre y las partidas sin registro', async () => {
    renderDetail()

    expect(await screen.findByTestId('total-credits')).toHaveTextContent('118.500')
    expect(screen.getByTestId('total-reconciled')).toHaveTextContent('98.500')
    const carried = (await screen.findByText(/OP-11/)).closest('tr')!
    expect(within(carried).getByText('De un período anterior')).toBeInTheDocument()
    expect(within(carried).getByRole('checkbox')).toBeChecked()
    expect(screen.getByText('Depósito sin identificar')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'LOT-000005' })).toHaveAttribute('href', '/payment-batches/2')
    expect(screen.queryByRole('button', { name: /Anular/ })).not.toBeInTheDocument()
  })

  it('marca con la fecha del extracto y desmarca', async () => {
    const mark = vi.spyOn(bankReconciliationsApi, 'mark').mockResolvedValue(detail)
    const unmark = vi.spyOn(bankReconciliationsApi, 'unmark').mockResolvedValue(detail)
    renderDetail()
    const user = userEvent.setup()

    const row = (await screen.findByText(/TR-5/)).closest('tr')!
    await user.type(within(row).getByLabelText(/Fecha en el extracto/), '2026-12-13')
    await user.click(within(row).getByRole('checkbox'))
    expect(mark).toHaveBeenCalledWith(4, [{ type: 'payment_batch_settlement', id: 5, statement_date: '2026-12-13' }])

    await user.click(within(screen.getByText(/OP-11/).closest('tr')!).getByRole('checkbox'))
    expect(unmark).toHaveBeenCalledWith(4, 21)
  })

  it('muestra el 409 de un movimiento ya conciliado en otra conciliación', async () => {
    vi.spyOn(bankReconciliationsApi, 'mark').mockRejectedValue(
      new ApiError('El movimiento ya está conciliado en otra conciliación.', 409, 'MOVEMENT_ALREADY_RECONCILED'),
    )
    const error = vi.spyOn(toast, 'error')
    renderDetail()
    const user = userEvent.setup()

    await user.click(within((await screen.findByText(/TR-5/)).closest('tr')!).getByRole('checkbox'))
    expect(error).toHaveBeenCalledWith('El movimiento ya está conciliado en otra conciliación.')
  })

  it('anota una partida y cierra avisando lo que queda sin conciliar', async () => {
    const addLine = vi.spyOn(bankReconciliationsApi, 'addLine').mockResolvedValue(detail)
    const close = vi.spyOn(bankReconciliationsApi, 'close').mockResolvedValue({ ...detail, status: { value: 'closed', label: 'Cerrada' } })
    renderDetail()
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Anotar partida' }))
    await user.type(screen.getByLabelText(/Fecha en el extracto/, { selector: '#statement_date, input[name="statement_date"]' }), '2026-12-14')
    await user.type(screen.getByLabelText(/Importe/), '15000')
    await user.type(screen.getByLabelText(/Descripción/), 'Intereses')
    await user.click(screen.getByRole('button', { name: 'Anotar' }))
    expect(addLine).toHaveBeenCalledWith(4, { statement_date: '2026-12-14', amount: 15000, description: 'Intereses' })

    await user.click(screen.getByRole('button', { name: /Cerrar conciliación/ }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText(/pasan a la próxima conciliación/)).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: 'Cerrar conciliación' }))
    expect(close).toHaveBeenCalledWith(4)
  })

  it('cerrada es de solo lectura; el administrador la anula con motivo', async () => {
    permissions.list.push('bank-reconciliations.cancel')
    const cancel = vi.spyOn(bankReconciliationsApi, 'cancel').mockResolvedValue(detail)
    renderDetail({
      ...detail,
      status: { value: 'closed', label: 'Cerrada' },
      closed_at: '2026-12-16T12:00:00-03:00',
      closed_by: { id: 1, name: 'Admin' },
      items: [{ id: 21, movement: marked, amount: '98500.00', credited_on: '2026-11-28', statement_date: null, is_carried_over: true }],
    })
    const user = userEvent.setup()

    expect(await screen.findByText('Movimientos conciliados')).toBeInTheDocument()
    expect(screen.getByText('Guardados al cerrar')).toBeInTheDocument()
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Cerrar conciliación/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Anotar partida' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Adjuntar extracto/ })).not.toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: /Anular/ }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByRole('textbox'), 'Se marcó la cuenta equivocada')
    await user.click(within(dialog).getByRole('button', { name: 'Anular' }))
    expect(cancel).toHaveBeenCalledWith(4, expect.objectContaining({ reason: 'Se marcó la cuenta equivocada' }))
  })
})

describe('BankReconciliationsPage (CON-04)', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    queryClient.clear()
  })

  function renderList() {
    vi.spyOn(bankReconciliationsApi, 'list').mockResolvedValue(page([reconciliation]))
    vi.spyOn(bankAccountsApi, 'list').mockResolvedValue(page([account]))
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <BankReconciliationsPage />
        </QueryClientProvider>
      </MemoryRouter>,
    )
  }

  it('lista el historial y abre una conciliación con la cuenta y el período', async () => {
    permissions.list = ['bank-reconciliations.index', 'bank-reconciliations.store']
    const create = vi.spyOn(bankReconciliationsApi, 'create').mockResolvedValue({ ...detail, id: 9 })
    renderList()
    const user = userEvent.setup()

    const row = (await screen.findByText('Hoja 12')).closest('tr')!
    expect(within(row).getByText('Abierta')).toBeInTheDocument()
    expect(within(row).getByText('Gs. 98.500')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: /Nueva conciliación/ }))
    await user.selectOptions(await screen.findByLabelText(/^Cuenta/), '3')
    await user.type(screen.getByLabelText(/Desde/), '2026-12-16')
    await user.type(screen.getByLabelText(/Hasta/), '2026-12-31')
    await user.click(screen.getByRole('button', { name: 'Abrir' }))
    expect(create).toHaveBeenCalledWith({
      bank_account_id: 3,
      period_start: '2026-12-16',
      period_end: '2026-12-31',
      statement_reference: null,
      notes: null,
    })
  })

  it('sin permiso de registrar no ofrece abrir una conciliación', async () => {
    permissions.list = ['bank-reconciliations.index']
    renderList()

    expect(await screen.findByText('Hoja 12')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Nueva conciliación/ })).not.toBeInTheDocument()
  })
})
