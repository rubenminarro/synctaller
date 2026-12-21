import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { bankAccountsApi, type BankAccount } from '@/features/bank-accounts/api'
import { cardProcessorsApi, type CardProcessor } from '@/features/card-processors/api'
import {
  cardSettlementsApi,
  paymentSettlementsApi,
  type CardSettlementDetail,
  type CardSettlementPreview,
  type PaymentSettlement,
  type PendingSettlementPayment,
} from '@/features/payment-settlements/api'
import { cardSettlementInput } from '@/features/payment-settlements/cardSettlementInput'
import { PaymentSettlementsPage } from '@/features/payment-settlements/PaymentSettlementsPage'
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
  created_at: '2026-12-18T10:00:00-03:00',
  updated_at: '2026-12-18T10:00:00-03:00',
}

const bancard: CardProcessor = {
  id: 2,
  name: 'Bancard',
  tax_id: null,
  is_active: true,
  notes: null,
  created_at: '2026-12-18T10:00:00-03:00',
  updated_at: '2026-12-18T10:00:00-03:00',
}

function cardPayment(id: number, amount: string): PendingSettlementPayment {
  return {
    id,
    invoice_id: 40 + id,
    invoice_number: `001-001-00000${40 + id}`,
    customer_name: 'Juan Pérez',
    receipt_number: null,
    payment_date: '2026-12-15',
    amount,
    change_amount: null,
    method: { value: 'card', label: 'Tarjeta' },
    reference: `VOU-${id}`,
    bank: null,
    status: { value: 'registered', label: 'Registrado' },
    settlement: null,
    created_at: '2026-12-15T10:00:00-03:00',
    pending_days: 3,
  }
}

const preview: CardSettlementPreview = {
  gross_amount: '165000.00',
  commission_amount: '4950.00',
  commission_vat_amount: '450.00',
  vat_withholding_amount: '1500.00',
  income_withholding_amount: '1500.00',
  expected_net_amount: '157050.00',
  credited_amount: '157000.00',
  difference_amount: '-50.00',
  lines: [
    { payment_id: 1, amount: '110000.00', net_amount: '104700.00' },
    { payment_id: 2, amount: '55000.00', net_amount: '52350.00' },
  ],
}

const line: PaymentSettlement = {
  id: 9,
  status: { value: 'confirmed', label: 'Acreditada' },
  payment: {
    id: 1,
    receipt_number: null,
    payment_date: '2026-12-15',
    amount: '110000.00',
    method: { value: 'card', label: 'Tarjeta' },
    reference: 'VOU-1',
    bank: null,
    status: { value: 'registered', label: 'Registrado' },
    invoice_id: 41,
    invoice_number: '001-001-0000041',
    customer_name: 'Juan Pérez',
  },
  bank_account: { id: 3, name: 'Itaú corriente', bank_name: 'Banco Itaú', account_number: '700-123456' },
  credited_on: '2026-12-18',
  credited_amount: '104700.00',
  bank_charges: '0.00',
  commission_amount: '3300.00',
  vat_withholding_amount: '1000.00',
  income_withholding_amount: '1000.00',
  card_settlement: { id: 4, document_number: '001-001-0004567', processor_name: 'Bancard' },
  payment_batch: null,
  difference_amount: '0.00',
  difference_reason: null,
  rejection_reason: null,
  notes: null,
  payment_needs_cancel: false,
  pending_approval: null,
  reconciliation: null,
  created_by: { id: 2, name: 'Ana Caja' },
  created_at: '2026-12-18T10:00:00-03:00',
  cancelled_at: null,
  cancelled_by: null,
  cancellation_reason: null,
  cancellation_reason_code: null,
}

const detail: CardSettlementDetail = {
  id: 4,
  status: { value: 'registered', label: 'Registrada' },
  processor: { id: 2, name: 'Bancard', tax_id: null },
  bank_account: { id: 3, name: 'Itaú corriente', bank_name: 'Banco Itaú', account_number: '700-123456' },
  document_number: '001-001-0004567',
  stamp_number: '16543210',
  document_date: '2026-12-18',
  credited_on: '2026-12-18',
  gross_amount: '165000.00',
  commission_amount: '4950.00',
  commission_vat_amount: '450.00',
  vat_withholding_amount: '1500.00',
  income_withholding_amount: '1500.00',
  expected_net_amount: '157050.00',
  credited_amount: '157050.00',
  difference_amount: '0.00',
  difference_reason: null,
  notes: null,
  lines_count: 1,
  pending_approval: null,
  reconciliation: null,
  created_by: { id: 2, name: 'Ana Caja' },
  created_at: '2026-12-18T10:00:00-03:00',
  cancelled_at: null,
  cancelled_by: null,
  cancellation_reason: null,
  cancellation_reason_code: null,
  lines: [
    {
      id: 9,
      status: { value: 'confirmed', label: 'Acreditada' },
      payment: line.payment,
      commission_amount: '3300.00',
      vat_withholding_amount: '1000.00',
      income_withholding_amount: '1000.00',
      net_amount: '104700.00',
    },
  ],
  documents: [],
}

const page = <T,>(items: T[]) => ({
  items,
  pagination: { total: items.length, perPage: 10, currentPage: 1, lastPage: 1 },
})

function renderPage() {
  vi.spyOn(paymentSettlementsApi, 'pending').mockResolvedValue(page([cardPayment(1, '110000.00'), cardPayment(2, '55000.00')]))
  vi.spyOn(paymentSettlementsApi, 'list').mockResolvedValue(page([line]))
  vi.spyOn(bankAccountsApi, 'list').mockResolvedValue(page([account]))
  vi.spyOn(cardProcessorsApi, 'list').mockResolvedValue(page([bancard]))
  vi.spyOn(cardSettlementsApi, 'list').mockResolvedValue(page([detail]))
  vi.spyOn(cardSettlementsApi, 'show').mockResolvedValue(detail)
  const previewSpy = vi.spyOn(cardSettlementsApi, 'preview').mockResolvedValue(preview)

  render(
    <MemoryRouter>
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <PaymentSettlementsPage />
      </QueryClientProvider>
    </MemoryRouter>,
  )

  return { previewSpy }
}

describe('cardSettlementInput (CON-02b)', () => {
  it('convierte los montos, recorta los textos y no manda los totales', () => {
    expect(
      cardSettlementInput({
        processorId: '2',
        bankAccountId: '3',
        documentNumber: ' 001-001-0004567 ',
        stampNumber: '16543210',
        documentDate: '2026-12-18',
        creditedOn: '2026-12-18',
        commissionVat: '450',
        creditedAmount: '157050',
        differenceReason: ' ',
        notes: '',
        lines: [{ paymentId: 1, commission: '3300', vatWithholding: '', incomeWithholding: '1000' }],
      }),
    ).toEqual({
      card_processor_id: 2,
      bank_account_id: 3,
      document_number: '001-001-0004567',
      stamp_number: '16543210',
      document_date: '2026-12-18',
      credited_on: '2026-12-18',
      commission_vat_amount: 450,
      credited_amount: 157050,
      difference_reason: null,
      notes: null,
      lines: [{ payment_id: 1, commission_amount: 3300, vat_withholding_amount: null, income_withholding_amount: 1000 }],
    })
  })
})

describe('Liquidaciones de tarjeta (CON-02b)', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    permissions.list = ['payment-settlements.index', 'payment-settlements.show', 'payment-settlements.confirm', 'payment-settlements.reject']
  })

  it('registra la liquidación de los cobros elegidos con los totales que calcula el backend', async () => {
    const { previewSpy } = renderPage()
    const register = vi.spyOn(cardSettlementsApi, 'register').mockResolvedValue({ pending: false, data: detail })
    const user = userEvent.setup()

    const button = await screen.findByRole('button', { name: /Registrar liquidación/ })
    expect(button).toBeDisabled()
    await user.click(await screen.findByLabelText(/Elegir para la liquidación el cobro de Gs\. 110\.000/))
    await user.click(screen.getByLabelText(/Elegir para la liquidación el cobro de Gs\. 55\.000/))
    await user.click(screen.getByRole('button', { name: 'Registrar liquidación (2)' }))

    const dialog = within(await screen.findByRole('dialog'))
    await user.selectOptions(await dialog.findByLabelText(/Procesadora/), '2')
    await user.type(dialog.getByLabelText(/N\.º de factura-liquidación/), '001-001-0004567')
    await user.type(dialog.getByLabelText(/Timbrado/), '16543210')
    await user.selectOptions(dialog.getByLabelText(/Cuenta del taller/), '3')
    await user.type(dialog.getByLabelText('Comisión del cobro de Gs. 110.000'), '3300')
    await user.type(dialog.getByLabelText('Comisión del cobro de Gs. 55.000'), '1650')
    await user.type(dialog.getByLabelText(/IVA de la comisión/), '450')
    await user.type(dialog.getByLabelText(/Importe acreditado/), '157000')

    // Los totales y la diferencia son los de la vista previa del backend.
    // La vista previa espera 400 ms entre llamadas: margen para corridas en paralelo.
    await waitFor(() => expect(previewSpy).toHaveBeenLastCalledWith(expect.objectContaining({ credited_amount: 157000, commission_vat_amount: 450 })), { timeout: 3000 })
    expect(await dialog.findByText('Gs. 157.050', {}, { timeout: 3000 })).toBeInTheDocument()
    expect(dialog.getByText('Gs. 104.700')).toBeInTheDocument()
    expect(dialog.getByText('Gs. -50')).toBeInTheDocument()

    await user.type(dialog.getByLabelText(/Motivo de la diferencia/), 'Redondeo de la procesadora')
    await user.click(dialog.getByRole('button', { name: 'Registrar' }))

    expect(register).toHaveBeenCalledWith(
      expect.objectContaining({
        card_processor_id: 2,
        bank_account_id: 3,
        document_number: '001-001-0004567',
        credited_amount: 157000,
        difference_reason: 'Redondeo de la procesadora',
        lines: [
          { payment_id: 1, commission_amount: 3300, vat_withholding_amount: null, income_withholding_amount: null },
          { payment_id: 2, commission_amount: 1650, vat_withholding_amount: null, income_withholding_amount: null },
        ],
      }),
    )
    await waitFor(() => expect(screen.getByRole('button', { name: 'Registrar liquidación' })).toBeDisabled())
  }, 15000) // Tipea muchos campos: con la máquina cargada pasa de los 5 s por omisión.

  it('muestra el error de una línea junto a su comisión', async () => {
    renderPage()
    vi.spyOn(cardSettlementsApi, 'register').mockRejectedValue(
      new ApiError('Datos inválidos.', 422, 'VALIDATION_ERROR', {
        'lines.0.commission_amount': ['La comisión y las retenciones no pueden superar el importe del cobro.'],
      }),
    )
    const user = userEvent.setup()

    await user.click(await screen.findByLabelText(/Elegir para la liquidación el cobro de Gs\. 110\.000/))
    await user.click(screen.getByRole('button', { name: 'Registrar liquidación (1)' }))
    const dialog = within(await screen.findByRole('dialog'))
    await user.click(dialog.getByRole('button', { name: 'Registrar' }))

    expect(await dialog.findByText('La comisión y las retenciones no pueden superar el importe del cobro.')).toBeInTheDocument()
    expect(dialog.getByLabelText('Comisión del cobro de Gs. 110.000')).toHaveClass('is-invalid')
  })

  it('la línea de una liquidación no se anula sola y la liquidación se ve con sus líneas', async () => {
    permissions.list.push('payment-settlements.cancel')
    renderPage()
    const user = userEvent.setup()

    await user.click(screen.getByRole('tab', { name: 'Acreditaciones' }))
    const row = (await screen.findByText(/Liquidación 001-001-0004567 · Bancard/)).closest('tr')!
    expect(within(row).getByText('comisión Gs. 3.300')).toBeInTheDocument()
    expect(within(row).queryByRole('button', { name: /Anular/ })).not.toBeInTheDocument()

    await user.click(screen.getByRole('tab', { name: 'Liquidaciones de tarjeta' }))
    await user.click(await screen.findByRole('button', { name: 'Ver la liquidación 001-001-0004567' }))
    const dialog = within(await screen.findByRole('dialog'))
    expect(await dialog.findByText('Gs. 104.700')).toBeInTheDocument()
    expect(dialog.getByText('Todavía no se adjuntó.')).toBeInTheDocument()
    expect(dialog.getByRole('button', { name: /Adjuntar factura-liquidación/ })).toBeInTheDocument()
    expect(dialog.getByRole('button', { name: /Anular/ })).toBeInTheDocument()
  })

  it('el cajero no anula la liquidación', async () => {
    renderPage()
    const user = userEvent.setup()

    await user.click(screen.getByRole('tab', { name: 'Liquidaciones de tarjeta' }))
    await user.click(await screen.findByRole('button', { name: 'Ver la liquidación 001-001-0004567' }))
    const dialog = within(await screen.findByRole('dialog'))
    expect(await dialog.findByText('Gs. 104.700')).toBeInTheDocument()
    expect(dialog.queryByRole('button', { name: /Anular/ })).not.toBeInTheDocument()
  })
})
