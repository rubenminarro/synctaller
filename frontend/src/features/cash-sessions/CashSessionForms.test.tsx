import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { cashSessionsApi, type CashSession } from '@/features/cash-sessions/api'
import { CloseCashSessionModal } from '@/features/cash-sessions/CashSessionForms'
import { CashSessionPicker } from '@/features/cash-sessions/CashSessionPicker'
import type { OperationApproval } from '@/features/operation-approvals/api'

vi.mock('@/features/auth/useAuth', () => ({
  useAuth: () => ({ can: () => true, user: { id: 1 } }),
}))

function session(id: number, name: string): CashSession {
  return {
    id,
    cash_register: { id, name },
    status: { value: 'open', label: 'Abierta' },
    opening_amount: '100000.00',
    opened_by: { id: 1, name: 'Ana Caja' },
    opened_at: '2026-12-16T08:00:00-03:00',
    expected_cash: null,
    counted_cash: null,
    difference: null,
    difference_reason: null,
    closed_at: null,
    created_at: '2026-12-16T08:00:00-03:00',
    updated_at: '2026-12-16T08:00:00-03:00',
  }
}

function renderWithClient(ui: React.ReactNode) {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter>{ui}</MemoryRouter>
    </QueryClientProvider>,
  )
}

afterEach(() => vi.restoreAllMocks())

describe('CashSessionPicker (COB-03)', () => {
  it('con una sola caja abierta la muestra sin pedir elegir', async () => {
    vi.spyOn(cashSessionsApi, 'current').mockResolvedValue({ sessions: [session(1, 'Caja mostrador')], sessionRequired: false })
    renderWithClient(<CashSessionPicker cash value={null} onChange={vi.fn()} />)

    expect(await screen.findByText('Caja mostrador')).toBeInTheDocument()
    expect(screen.queryByRole('combobox')).not.toBeInTheDocument()
  })

  it('con varias cajas abiertas pide elegir y devuelve el id', async () => {
    vi.spyOn(cashSessionsApi, 'current').mockResolvedValue({
      sessions: [session(1, 'Caja mostrador'), session(2, 'Caja taller')],
      sessionRequired: false,
    })
    const onChange = vi.fn()
    renderWithClient(<CashSessionPicker cash value={null} onChange={onChange} />)

    await userEvent.setup().selectOptions(await screen.findByLabelText(/Caja/), 'Caja taller')

    expect(onChange).toHaveBeenCalledWith(2)
  })

  it('sin caja abierta avisa solo si el taller la exige y el pago es en efectivo', async () => {
    vi.spyOn(cashSessionsApi, 'current').mockResolvedValue({ sessions: [], sessionRequired: true })
    const { unmount } = renderWithClient(<CashSessionPicker cash value={null} onChange={vi.fn()} />)

    expect(await screen.findByRole('alert')).toHaveTextContent('exige una caja abierta')
    unmount()

    const current = vi.spyOn(cashSessionsApi, 'current')
    renderWithClient(<CashSessionPicker cash={false} value={null} onChange={vi.fn()} />)
    await vi.waitFor(() => expect(current).toHaveBeenCalled())
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })
})

describe('CloseCashSessionModal (COB-04)', () => {
  const detail: CashSession = {
    ...session(5, 'Caja mostrador'),
    summary: {
      expected_cash: '150000.00',
      breakdown: {
        opening_amount: '100000.00',
        payments: '50000.00',
        payments_cancelled: '0.00',
        supplier_payments: '0.00',
        supplier_payments_cancelled: '0.00',
        income: '0.00',
        expense: '0.00',
        withdrawal: '0.00',
      },
      payments_by_method: [],
      supplier_payments_by_method: [],
      checks: [],
    },
  }

  it('envía lo contado y la justificación, y avisa si el cierre quedó pendiente', async () => {
    vi.spyOn(cashSessionsApi, 'show').mockResolvedValue(detail)
    const close = vi.spyOn(cashSessionsApi, 'close').mockResolvedValue({ pending: true, approval: { id: 9 } as OperationApproval })
    const onClose = vi.fn()
    const user = userEvent.setup()
    renderWithClient(<CloseCashSessionModal sessionId={5} onClose={onClose} />)

    await user.type(await screen.findByLabelText(/Efectivo contado/), '140000')
    expect(screen.getByText(/Faltante de/)).toBeInTheDocument()
    await user.type(screen.getByLabelText(/Justificación/), 'Vuelto mal dado')
    await user.click(screen.getByRole('button', { name: 'Cerrar caja' }))

    expect(close).toHaveBeenCalledWith(5, { counted_cash: 140000, difference_reason: 'Vuelto mal dado' })
    expect(onClose).toHaveBeenCalled()
  })
})
