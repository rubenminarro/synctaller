import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { ReactNode } from 'react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { clientsApi } from '@/features/clients/api'
import { paymentBatchesApi, type PaymentBatch, type PaymentBatchPreview } from '@/features/payment-batches/api'
import { PaymentBatchFormPage } from '@/features/payment-batches/PaymentBatchFormPage'
import { PendingBatchesTable } from '@/features/payment-batches/PaymentBatchesPage'
import { ApiError } from '@/services/api'

const permissions = { list: [] as string[] }
vi.mock('@/features/auth/useAuth', () => ({
  useAuth: () => ({ can: (permission: string) => permissions.list.includes(permission), user: { id: 1 } }),
}))

const page = <T,>(items: T[]) => ({ items, pagination: { total: items.length, perPage: 10, currentPage: 1, lastPage: 1 } })

function wrap(children: ReactNode) {
  return render(
    <MemoryRouter>
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>{children}</QueryClientProvider>
    </MemoryRouter>,
  )
}

const openInvoice = (id: number, balance: string) => ({
  invoice_id: id,
  number: `001-001-00000${id}`,
  issue_date: '2026-12-01',
  condition: 'Crédito',
  due_date: '2026-12-31',
  days_overdue: 0,
  work_order_code: null,
  claim_code: null,
  total: balance,
  paid_total: '0.00',
  credited_total: '0.00',
  withheld_total: '0.00',
  balance,
})

const preview = (difference: string): PaymentBatchPreview => ({
  transfer_amount: '1500000.00',
  payments_total: '1500000.00',
  withholdings_total: '0.00',
  difference_amount: difference,
  credit_remainder_amount: '0.00',
  invoices: [
    { invoice_id: 11, number: '001-001-0000011', issue_date: '2026-12-01', condition: 'credit', balance: '1000000.00', payment_amount: '1000000.00', withholding_amount: '0.00', balance_after: '0.00' },
    { invoice_id: 12, number: '001-001-0000012', issue_date: '2026-12-01', condition: 'credit', balance: '800000.00', payment_amount: '500000.00', withholding_amount: '0.00', balance_after: '300000.00' },
  ],
})

async function fillForm() {
  vi.spyOn(clientsApi, 'list').mockResolvedValue(page([{ id: 7, display_name: 'Seguros del Sur', document_number: '80012345-6', phone: '021', email: 'a@b.py' }]) as never)
  vi.spyOn(clientsApi, 'statement').mockResolvedValue({ pending_invoices: [openInvoice(11, '1000000.00'), openInvoice(12, '800000.00')] } as never)
  const user = userEvent.setup()
  wrap(<PaymentBatchFormPage />)

  await user.type(screen.getByPlaceholderText(/Documento, nombre/), 'Seguros')
  await user.click(await screen.findByRole('option', { name: /Seguros del Sur/ }))
  await user.type(screen.getByLabelText(/Número de operación/), 'OP-1')
  await user.type(screen.getByLabelText(/Importe de la transferencia/), '1500000')
  await user.type(await screen.findByLabelText('Cobro de la factura 001-001-0000011'), '1000000')
  await user.type(screen.getByLabelText('Cobro de la factura 001-001-0000012'), '500000')
  return user
}

describe('PaymentBatchFormPage', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    permissions.list = ['payment-batches.store']
  })

  it('registra solo después de una vista previa sin diferencia, con el cuerpo armado', async () => {
    const previewSpy = vi.spyOn(paymentBatchesApi, 'preview').mockResolvedValue(preview('0.00'))
    const register = vi.spyOn(paymentBatchesApi, 'register').mockResolvedValue({ id: 3 } as never)
    const user = await fillForm()

    expect(screen.getByRole('button', { name: /Registrar lote/ })).toBeDisabled()
    await user.click(screen.getByRole('button', { name: /Vista previa/ }))
    expect(await screen.findByText('La transferencia queda imputada entera.')).toBeInTheDocument()
    expect(previewSpy).toHaveBeenCalledWith(
      expect.objectContaining({
        client_id: 7,
        reference: 'OP-1',
        transfer_amount: 1500000,
        payments: [
          { invoice_id: 11, amount: 1000000 },
          { invoice_id: 12, amount: 500000 },
        ],
        withholdings: [],
      }),
    )

    await user.click(screen.getByRole('button', { name: /Registrar lote/ }))
    await waitFor(() => expect(register).toHaveBeenCalledTimes(1))
  })

  it('con diferencia no habilita registrar, y un cambio descarta la vista previa', async () => {
    vi.spyOn(paymentBatchesApi, 'preview').mockResolvedValue(preview('200000.00'))
    const user = await fillForm()

    await user.click(screen.getByRole('button', { name: /Vista previa/ }))
    expect(await screen.findByText(/Falta imputar/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Registrar lote/ })).toBeDisabled()

    await user.type(screen.getByLabelText('Cobro de la factura 001-001-0000012'), '0')
    expect(screen.queryByText(/Falta imputar/)).not.toBeInTheDocument()
  })

  it('muestra el error 422 de una línea debajo de su factura', async () => {
    vi.spyOn(paymentBatchesApi, 'preview').mockRejectedValue(
      new ApiError('El cobro supera el saldo.', 422, 'PAYMENT_BATCH_EXCEEDS_BALANCE', { 'payments.1.amount': ['Supera el saldo de la factura.'] }),
    )
    const user = await fillForm()

    await user.click(screen.getByRole('button', { name: /Vista previa/ }))
    expect(await screen.findByText('Supera el saldo de la factura.')).toBeInTheDocument()
    expect(screen.getByLabelText('Cobro de la factura 001-001-0000012')).toHaveClass('is-invalid')
    expect(screen.getByLabelText('Cobro de la factura 001-001-0000011')).not.toHaveClass('is-invalid')
  })
})

const pendingBatch = {
  id: 4,
  code: 'LOT-000004',
  status: { value: 'registered', label: 'Registrado' },
  client: { id: 7, display_name: 'Seguros del Sur', document_number: '80012345-6' },
  method: { value: 'transfer', label: 'Transferencia' },
  batch_date: '2026-12-18',
  reference: 'OP-1',
  bank: null,
  transfer_amount: '1500000.00',
  notes: null,
  invoices_count: 2,
  settlement: null,
  pending_days: 1,
  pending_approval: null,
} as unknown as PaymentBatch

describe('PendingBatchesTable', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
  })

  it('muestra el lote como una fila y rechaza con motivo', async () => {
    permissions.list = ['payment-settlements.confirm', 'payment-settlements.reject']
    const list = vi.spyOn(paymentBatchesApi, 'list').mockResolvedValue(page([pendingBatch]))
    const reject = vi.spyOn(paymentBatchesApi, 'rejectSettlement').mockResolvedValue({} as never)
    const user = userEvent.setup()
    wrap(<PendingBatchesTable />)

    expect(await screen.findByText('LOT-000004')).toBeInTheDocument()
    expect(screen.getByText(/Seguros del Sur · 2 facturas/)).toBeInTheDocument()
    expect(list).toHaveBeenCalledWith(expect.objectContaining({ settlement_status: 'pending' }))

    await user.click(screen.getByRole('button', { name: /Rechazar: la transferencia del lote LOT-000004/ }))
    await user.type(screen.getByLabelText(/Motivo del rechazo/), 'No llegó')
    await user.click(screen.getByRole('button', { name: 'Rechazar' }))
    await waitFor(() => expect(reject).toHaveBeenCalledWith(4, 'No llegó'))
  })

  it('sin permisos de acreditación, la fila no ofrece acciones', async () => {
    permissions.list = []
    vi.spyOn(paymentBatchesApi, 'list').mockResolvedValue(page([pendingBatch]))
    wrap(<PendingBatchesTable />)

    expect(await screen.findByText('LOT-000004')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Confirmar la acreditación/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Rechazar/ })).not.toBeInTheDocument()
  })
})
