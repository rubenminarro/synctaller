import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import { invoicesApi, type Invoice } from '@/features/invoices/api'
import { InvoiceDetailPage } from '@/features/invoices/InvoiceDetailPage'
import type { OperationApproval } from '@/features/operation-approvals/api'
import { toast } from '@/lib/toast'

vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: () => true, user: { id: 1 } }) }))

const issued: Invoice = {
  id: 7,
  number: '001-001-0000007',
  status: { value: 'issued', label: 'Emitida' },
  kind: { value: 'standard', label: 'Factura' },
  work_order_id: 1,
  client_id: 1,
  stamp: { id: 1, stamp_number: '12345678', valid_from: null, valid_until: null },
  issuer_snapshot_available: true,
  issuer: null,
  customer: { name: 'Ana Gomez', tax_id: '1234567', address: null, phone: null, email: null, missing: ['address', 'phone', 'email'] },
  condition: { value: 'cash', label: 'Contado' },
  issue_date: '2026-10-31',
  due_date: null,
  is_cancellable: false,
  items: [],
  totals: { exempt: '0', taxed_5: '0', taxed_10: '110000', iva_5: '0', iva_10: '10000', iva_total: '10000', discount: '0', total: '110000' },
  payment_summary: { paid_total: '0.00', credited_total: '0.00', withheld_total: '0.00', balance: '110000.00', status: 'unpaid', vat_withholding_suggestion: null },
  payments: [],
  credit_notes: [],
  withholdings: [],
  issued_at: '2026-10-31T15:00:00Z',
  issued_by: 1,
  cancelled_at: null,
  cancelled_by: null,
  cancellation_reason: null,
  cancellation_reason_code: null,
  created_by: 1,
  created_at: '2026-10-31T14:00:00Z',
  updated_at: '2026-10-31T15:00:00Z',
}

function renderPage(invoice: Invoice) {
  vi.spyOn(invoicesApi, 'show').mockResolvedValue(invoice)
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={[`/invoices/${invoice.id}`]}>
        <Routes>
          <Route path="/invoices/:id" element={<InvoiceDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('anulación de la factura (V19)', () => {
  it('dentro del mes de emisión ofrece anular', async () => {
    renderPage({ ...issued, issue_date: '2026-11-25', is_cancellable: true })

    expect(await screen.findByRole('button', { name: 'Anular' })).toBeInTheDocument()
    expect(screen.queryByText(/Emitida en un mes anterior/)).not.toBeInTheDocument()
  })

  it('de un mes anterior no ofrece anular y remite a la nota de crédito', async () => {
    renderPage(issued)

    expect(await screen.findByText(/Emitida en un mes anterior: ya no se puede anular/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Anular' })).not.toBeInTheDocument()
  })
})

describe('anulación pendiente de aprobación (SEG-04)', () => {
  it('muestra la solicitud, no ofrece anular otra vez y deja retirarla a quien la pidió', async () => {
    renderPage({
      ...issued,
      is_cancellable: true,
      pending_approval: { id: 4, requested_by: { id: 1, name: 'Ana Admin' }, requested_at: '2026-11-25T12:00:00Z' },
    })

    expect(await screen.findByText('Anulación pendiente de aprobación.')).toBeInTheDocument()
    expect(screen.getByText(/La pidió Ana Admin/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Retirar solicitud' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Anular' })).not.toBeInTheDocument()
  })

  it('la solicitud de otro usuario no se puede retirar', async () => {
    renderPage({
      ...issued,
      is_cancellable: true,
      pending_approval: { id: 4, requested_by: { id: 2, name: 'Beto Admin' }, requested_at: '2026-11-25T12:00:00Z' },
    })

    expect(await screen.findByText(/La pidió Beto Admin/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Retirar solicitud' })).not.toBeInTheDocument()
  })

  it('con 202 avisa que quedó pendiente en lugar de anulada', async () => {
    renderPage({ ...issued, issue_date: '2026-11-25', is_cancellable: true })
    const success = vi.spyOn(toast, 'success')
    vi.spyOn(invoicesApi, 'cancel').mockResolvedValue({ pending: true, approval: { id: 4 } as OperationApproval })
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Anular' }))
    await user.type(screen.getByLabelText(/Motivo/), 'Factura duplicada')
    await user.click(screen.getByRole('button', { name: 'Anular factura' }))

    expect(invoicesApi.cancel).toHaveBeenCalledWith(7, { reason: 'Factura duplicada', reason_code: null })
    expect(success).toHaveBeenCalledWith(expect.stringMatching(/pendiente de aprobación/))
  })
})

describe('copia de los datos del emisor (FAC-01)', () => {
  it('una factura sin copia avisa que su PDF muestra los datos actuales', async () => {
    renderPage({ ...issued, issuer_snapshot_available: false })

    expect(await screen.findByText(/anterior a la copia de los datos del emisor/)).toBeInTheDocument()
  })

  it('con copia, o en borrador, no avisa', async () => {
    renderPage(issued)

    expect(await screen.findByText(/Emitida en un mes anterior/)).toBeInTheDocument()
    expect(screen.queryByText(/anterior a la copia de los datos del emisor/)).not.toBeInTheDocument()
  })
})

describe('anticipos (COB-08)', () => {
  const line = (id: number, total: string, advance: { id: number; number: string } | null) => ({
    id,
    source: { type: advance ? 'invoice' : 'work_order_item', id },
    description: advance ? `Anticipo, factura ${advance.number}` : 'Cambio de aceite',
    quantity: '1.000',
    tax_rate: { value: 10 as const, label: 'IVA 10%' },
    base_unit_price: total,
    unit_price: total,
    gross_amount: total,
    discount: '0',
    total,
    advance_invoice: advance,
  })

  it('un anticipo descontado remite a la factura final y no ofrece anular', async () => {
    renderPage({
      ...issued,
      issue_date: '2026-11-25',
      is_cancellable: true,
      kind: { value: 'advance', label: 'Factura de anticipo' },
      deducted_in: { id: 12, number: '001-001-0000012', status: 'issued' },
    })

    expect(await screen.findByText(/Factura de anticipo descontada en la factura/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: '001-001-0000012' })).toHaveAttribute('href', '/invoices/12')
    expect(screen.queryByRole('button', { name: 'Anular' })).not.toBeInTheDocument()
  })

  it('la línea que descuenta el anticipo enlaza a él y no se edita', async () => {
    renderPage({
      ...issued,
      number: null,
      status: { value: 'draft', label: 'Borrador' },
      items: [line(1, '225781.00', null), line(2, '-110000.00', { id: 5, number: '001-001-0000005' })],
    })

    expect(await screen.findByRole('link', { name: 'Ver la factura de anticipo' })).toHaveAttribute('href', '/invoices/5')
    expect(screen.getByRole('button', { name: 'Editar Cambio de aceite' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Editar Anticipo/ })).not.toBeInTheDocument()
  })
})
