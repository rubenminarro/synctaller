import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { bankAccountsApi, type BankAccount } from '@/features/bank-accounts/api'
import {
  paymentSettlementsApi,
  type PaymentSettlement,
  type PendingSettlementPayment,
} from '@/features/payment-settlements/api'
import { PaymentSettlementsPage } from '@/features/payment-settlements/PaymentSettlementsPage'
import { settlementConfirmInput } from '@/features/payment-settlements/settlementInput'
import { toast } from '@/lib/toast'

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
  created_at: '2026-12-18T10:00:00-03:00',
  updated_at: '2026-12-18T10:00:00-03:00',
}

function pendingPayment(id: number, method: 'transfer' | 'check' | 'card', amount: string): PendingSettlementPayment {
  const labels = { transfer: 'Transferencia', check: 'Cheque', card: 'Tarjeta' }
  return {
    id,
    invoice_id: 40,
    invoice_number: '001-001-0000040',
    customer_name: 'Juan Pérez',
    receipt_number: null,
    payment_date: '2026-12-15',
    amount,
    change_amount: null,
    method: { value: method, label: labels[method] },
    reference: `OP-${id}`,
    bank: null,
    status: { value: 'registered', label: 'Registrado' },
    settlement: null,
    created_at: '2026-12-15T10:00:00-03:00',
    pending_days: 3,
  }
}

const rejected: PaymentSettlement = {
  id: 9,
  status: { value: 'rejected', label: 'Rechazada' },
  payment: {
    id: 7,
    receipt_number: null,
    payment_date: '2026-12-15',
    amount: '50000.00',
    method: { value: 'check', label: 'Cheque' },
    reference: 'CH-1',
    bank: 'Banco Continental',
    status: { value: 'registered', label: 'Registrado' },
    invoice_id: 40,
    invoice_number: '001-001-0000040',
    customer_name: 'Juan Pérez',
  },
  bank_account: null,
  credited_on: null,
  credited_amount: null,
  bank_charges: '0.00',
  commission_amount: '0.00',
  vat_withholding_amount: '0.00',
  income_withholding_amount: '0.00',
  card_settlement: null,
  payment_batch: null,
  difference_amount: '0.00',
  difference_reason: null,
  rejection_reason: 'Cheque sin fondos',
  notes: null,
  payment_needs_cancel: true,
  pending_approval: null,
  reconciliation: null,
  created_by: { id: 2, name: 'Ana Caja' },
  created_at: '2026-12-18T10:00:00-03:00',
  cancelled_at: null,
  cancelled_by: null,
  cancellation_reason: null,
  cancellation_reason_code: null,
}

const page = <T,>(items: T[]) => ({
  items,
  pagination: { total: items.length, perPage: 10, currentPage: 1, lastPage: 1 },
})

function renderPage() {
  vi.spyOn(paymentSettlementsApi, 'pending').mockResolvedValue(
    page([pendingPayment(5, 'transfer', '100000.00'), pendingPayment(6, 'card', '20000.00')]),
  )
  vi.spyOn(paymentSettlementsApi, 'list').mockResolvedValue(page([rejected]))
  vi.spyOn(bankAccountsApi, 'list').mockResolvedValue(page([account]))

  render(
    <MemoryRouter>
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <PaymentSettlementsPage />
      </QueryClientProvider>
    </MemoryRouter>,
  )
}

describe('settlementConfirmInput (CON-02a)', () => {
  it('convierte los montos, manda los opcionales vacíos en null y no manda la diferencia', () => {
    expect(
      settlementConfirmInput({
        bankAccountId: '3',
        creditedOn: '2026-12-18',
        creditedAmount: '98500',
        bankCharges: '',
        differenceReason: '  ',
        notes: ' Extracto ',
      }),
    ).toEqual({
      bank_account_id: 3,
      credited_on: '2026-12-18',
      credited_amount: 98500,
      bank_charges: null,
      difference_reason: null,
      notes: 'Extracto',
    })
  })
})

describe('PaymentSettlementsPage (CON-02a)', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    permissions.list = ['payment-settlements.index', 'payment-settlements.confirm', 'payment-settlements.reject']
  })

  it('la tarjeta no se confirma por cobro: se elige para la liquidación', async () => {
    renderPage()

    const transfer = (await screen.findByText('OP-5')).closest('tr')!
    expect(within(transfer).getByRole('button', { name: /Confirmar la acreditación/ })).toBeInTheDocument()
    expect(within(transfer).getByRole('button', { name: /Rechazar/ })).toBeInTheDocument()
    expect(within(transfer).getByText('hace 3 día(s)')).toBeInTheDocument()

    const card = screen.getByText('OP-6').closest('tr')!
    expect(within(card).queryByRole('button', { name: /Confirmar la acreditación/ })).not.toBeInTheDocument()
    expect(within(card).getByText('Elegir y registrar la liquidación')).toBeInTheDocument()
    expect(within(card).getByRole('button', { name: /Rechazar/ })).toBeInTheDocument()
  })

  it('confirma con la cuenta, el importe y los gastos, y avisa si queda en aprobación', async () => {
    const confirm = vi.spyOn(paymentSettlementsApi, 'confirm').mockResolvedValue({
      pending: true,
      approval: {} as never,
    })
    const success = vi.spyOn(toast, 'success')
    renderPage()
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: /Confirmar la acreditación del cobro de/ }))
    await user.selectOptions(await screen.findByLabelText(/Cuenta del taller/), '3')
    const amount = screen.getByLabelText(/Importe acreditado/)
    await user.clear(amount)
    await user.type(amount, '98500')
    await user.type(screen.getByLabelText(/Gastos bancarios/), '1000')
    expect(screen.getByText(/Diferencia de referencia: Gs\. -500/)).toBeInTheDocument()
    await user.type(screen.getByLabelText(/Motivo de la diferencia/), 'Redondeo del banco')
    await user.click(screen.getByRole('button', { name: 'Confirmar' }))

    expect(confirm).toHaveBeenCalledWith(5, expect.objectContaining({
      bank_account_id: 3,
      credited_amount: 98500,
      bank_charges: 1000,
      difference_reason: 'Redondeo del banco',
    }))
    expect(success).toHaveBeenCalledWith(expect.stringMatching(/quedó pendiente de aprobación/))
  })

  it('sin el permiso de anular, la acreditación rechazada se ve sin acciones', async () => {
    renderPage()
    const user = userEvent.setup()

    await user.click(screen.getByRole('tab', { name: 'Acreditaciones' }))
    const row = (await screen.findByText('Cheque sin fondos')).closest('tr')!
    expect(within(row).getByText('Cobro a anular')).toBeInTheDocument()
    expect(within(row).getByText('No llegó')).toBeInTheDocument()
    expect(within(row).queryByRole('button', { name: /Anular/ })).not.toBeInTheDocument()
  })

  it('el administrador anula con motivo', async () => {
    permissions.list.push('payment-settlements.cancel')
    const cancel = vi.spyOn(paymentSettlementsApi, 'cancel').mockResolvedValue({ ...rejected, status: { value: 'cancelled', label: 'Anulada' } })
    renderPage()
    const user = userEvent.setup()

    await user.click(screen.getByRole('tab', { name: 'Acreditaciones' }))
    await user.click(await screen.findByRole('button', { name: /Anular la acreditación/ }))
    const dialog = screen.getByRole('dialog')
    await user.type(within(dialog).getByLabelText(/Motivo/), 'Cargado en la factura equivocada')
    await user.click(within(dialog).getByRole('button', { name: 'Anular' }))

    expect(cancel).toHaveBeenCalledWith(9, { reason: 'Cargado en la factura equivocada', reason_code: null })
  })

  it('la fila de un lote y la acreditación conciliada no se anulan desde la lista', async () => {
    permissions.list.push('payment-settlements.cancel', 'bank-reconciliations.index')
    const credited = { ...rejected, status: { value: 'confirmed' as const, label: 'Acreditada' }, bank_account: account, credited_on: '2026-12-18', credited_amount: '100000.00', rejection_reason: null, payment_needs_cancel: false }
    vi.spyOn(paymentSettlementsApi, 'list').mockResolvedValue(
      page([
        { ...credited, id: 21, payment: { ...credited.payment, invoice_number: '001-001-0000901' }, payment_batch: { id: 2, code: 'LOT-000002' } },
        {
          ...credited,
          id: 22,
          payment: { ...credited.payment, invoice_number: '001-001-0000902' },
          reconciliation: { id: 4, status: { value: 'closed', label: 'Cerrada' }, period_start: '2026-12-01', period_end: '2026-12-31', bank_account_name: 'Itaú corriente' },
        },
      ]),
    )
    vi.spyOn(paymentSettlementsApi, 'pending').mockResolvedValue(page([]))
    vi.spyOn(bankAccountsApi, 'list').mockResolvedValue(page([account]))
    render(
      <MemoryRouter>
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
          <PaymentSettlementsPage />
        </QueryClientProvider>
      </MemoryRouter>,
    )
    const user = userEvent.setup()

    await user.click(screen.getByRole('tab', { name: 'Acreditaciones' }))
    const batchRow = (await screen.findByText('001-001-0000901')).closest('tr')!
    expect(within(batchRow).getByRole('link', { name: 'Lote LOT-000002' })).toHaveAttribute('href', '/payment-batches/2')
    expect(within(batchRow).queryByRole('button', { name: /Anular/ })).not.toBeInTheDocument()
    const reconciledRow = screen.getByText('001-001-0000902').closest('tr')!
    expect(within(reconciledRow).getByRole('link', { name: 'Conciliado (01/12/2026 al 31/12/2026)' })).toHaveAttribute('href', '/bank-reconciliations/4')
    expect(within(reconciledRow).queryByRole('button', { name: /Anular/ })).not.toBeInTheDocument()
  })
})
