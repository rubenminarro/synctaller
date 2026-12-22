import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { ReactNode } from 'react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { bankAccountsApi } from '@/features/bank-accounts/api'
import { cashSessionsApi } from '@/features/cash-sessions/api'
import { clientCreditsApi, refundBody, type ClientCredit, type RefundInput } from '@/features/client-credits/api'
import { ApplyCreditModal, RefundModal } from '@/features/client-credits/CreditForms'
import { invoicesApi } from '@/features/invoices/api'

vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: () => false, user: { id: 1 } }) }))

const page = <T,>(items: T[]) => ({ items, pagination: { total: items.length, perPage: 100, currentPage: 1, lastPage: 1 } })

function wrap(children: ReactNode) {
  return render(
    <MemoryRouter>
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>{children}</QueryClientProvider>
    </MemoryRouter>,
  )
}

const credit = {
  id: 5,
  code: 'SAF-000005',
  client: { id: 7, display_name: 'Ana Gómez', document_number: '1234567' },
  credit_date: '2026-12-01',
  available: '100000.00',
} as ClientCredit

const refund = (changes: Partial<RefundInput> = {}): RefundInput => ({
  amount: 40000,
  method: 'cash',
  refund_date: '2026-12-10',
  bank_account_id: 3,
  reference: ' TRF-1 ',
  reason: ' Lo pidió el cliente ',
  ...changes,
})

afterEach(() => vi.restoreAllMocks())

describe('refundBody (COB-07)', () => {
  it('en efectivo no manda cuenta ni referencia', () => {
    expect(refundBody(refund())).toMatchObject({ method: 'cash', bank_account_id: null, reference: null, reason: 'Lo pidió el cliente' })
  })

  it('por transferencia manda la cuenta y la referencia recortada', () => {
    expect(refundBody(refund({ method: 'transfer' }))).toMatchObject({ bank_account_id: 3, reference: 'TRF-1' })
  })
})

describe('ApplyCreditModal', () => {
  it('ofrece solo las facturas con saldo y propone el menor entre el disponible y el saldo', async () => {
    const list = vi.spyOn(invoicesApi, 'list').mockResolvedValue(
      page([
        { id: 11, number: '001-001-0000011', issue_date: '2026-12-02', balance: '30000.00' },
        { id: 12, number: '001-001-0000012', issue_date: '2026-12-03', balance: '0.00' },
      ]) as never,
    )
    const apply = vi.spyOn(clientCreditsApi, 'apply').mockResolvedValue({} as never)
    const user = userEvent.setup()
    wrap(<ApplyCreditModal credit={credit} onClose={() => undefined} />)

    await waitFor(() => expect(list).toHaveBeenCalledWith({ client_id: 7, status: 'issued', per_page: 100 }))
    const select = await screen.findByLabelText(/Factura/)
    expect(screen.queryByRole('option', { name: /0000012/ })).not.toBeInTheDocument()
    await user.selectOptions(select, '11')
    expect(screen.getByLabelText(/Importe/)).toHaveValue(30000)

    await user.click(screen.getByRole('button', { name: 'Aplicar' }))
    await waitFor(() => expect(apply).toHaveBeenCalledWith(5, expect.objectContaining({ invoice_id: 11, amount: 30000, notes: null })))
  })
})

describe('RefundModal', () => {
  it('en efectivo sin caja abierta avisa que hace falta una, aunque el taller no la exija', async () => {
    vi.spyOn(cashSessionsApi, 'current').mockResolvedValue({ sessions: [], sessionRequired: false })
    vi.spyOn(bankAccountsApi, 'list').mockResolvedValue(page([]) as never)
    const user = userEvent.setup()
    wrap(<RefundModal credit={credit} onClose={() => undefined} />)

    await user.selectOptions(screen.getByLabelText(/Medio/), 'cash')
    expect(await screen.findByText(/sale de una caja abierta y no tiene ninguna/)).toBeInTheDocument()
  })

  it('una devolución que espera aprobación lo avisa y no descarga la constancia', async () => {
    vi.spyOn(cashSessionsApi, 'current').mockResolvedValue({ sessions: [], sessionRequired: false })
    vi.spyOn(bankAccountsApi, 'list').mockResolvedValue(page([{ id: 3, name: 'Itaú', bank_name: 'Itaú', account_number: '1' }]) as never)
    const refundCall = vi.spyOn(clientCreditsApi, 'refund').mockResolvedValue({ pending: true, approval: {} as never })
    const pdf = vi.spyOn(clientCreditsApi, 'refundPdf').mockResolvedValue()
    const onClose = vi.fn()
    const user = userEvent.setup()
    wrap(<RefundModal credit={credit} onClose={onClose} />)

    await screen.findByRole('option', { name: /Itaú/ })
    await user.selectOptions(screen.getByLabelText(/Cuenta del taller/), '3')
    await user.type(screen.getByLabelText(/Referencia/), 'TRF-9')
    await user.type(screen.getByLabelText(/Motivo/), 'Pedido del cliente')
    await user.click(screen.getByRole('button', { name: 'Devolver' }))

    await waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(refundCall).toHaveBeenCalledWith(5, expect.objectContaining({ method: 'transfer', amount: 100000, bank_account_id: 3, reference: 'TRF-9', cash_session_id: null }))
    expect(pdf).not.toHaveBeenCalled()
  })
})
