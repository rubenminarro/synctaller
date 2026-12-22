import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defaultStatementPeriod } from '@/features/clients/api'
import { collectionContacts, insurersApi, type InsurerStatement, type StatementClaim } from '@/features/insurers/api'
import { InsurerStatementCard } from '@/features/insurers/InsurerStatementCard'

let permissions: string[] = []
vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: (permission: string) => permissions.includes(permission) }) }))

const claim: StatementClaim = {
  id: 9,
  code: 'SIN-000009',
  claim_number: 'S-12345',
  policy_number: 'POL-77',
  plate: 'ABC 123',
  insured_name: 'Ana Gómez',
}

function statement(): InsurerStatement {
  return {
    insurer: {
      id: 3,
      code: 'ASE-000003',
      status: { value: 'active', label: 'Activa' },
      payment_term_days: 30,
      billing_recipient: { name: 'Seguros del Sur S.A.', email: 'cobros@example.com', source: 'client' },
    },
    client: { id: 12, display_name: 'Seguros del Sur S.A.', document_number: '80012345-6', address: null, phone: '021', email: 'cobros@example.com' },
    from: '2026-09-22',
    to: '2026-12-22',
    as_of: '2026-12-22',
    summary: {
      balance: '2080000.00',
      overdue: '2080000.00',
      pending_invoices_count: 2,
      oldest_due_date: '2026-11-07',
      max_days_overdue: 45,
      credit_available: '0.00',
      payment_term_days: 30,
      aging: { not_overdue: '0.00', days_1_30: '1980000.00', days_31_60: '100000.00', days_61_90: '0.00', days_over_90: '0.00' },
    },
    opening_balance: '0.00',
    movements: [
      {
        date: '2026-11-07',
        type: 'invoice',
        document_id: 21,
        document_number: '001-001-0000021',
        invoice_id: 21,
        invoice_number: '001-001-0000021',
        description: 'Factura 001-001-0000021',
        debit: '1980000.00',
        credit: '0.00',
        balance: '1980000.00',
        claim,
      },
    ],
    total_debit: '1980000.00',
    total_credit: '0.00',
    closing_balance: '1980000.00',
    pending_invoices: [
      {
        invoice_id: 21,
        number: '001-001-0000021',
        issue_date: '2026-11-07',
        condition: 'Crédito',
        due_date: '2026-12-07',
        days_overdue: 15,
        work_order_code: 'OT-000004',
        claim_code: 'SIN-000009',
        total: '1980000.00',
        paid_total: '0.00',
        credited_total: '0.00',
        withheld_total: '0.00',
        balance: '1980000.00',
        claim,
      },
    ],
    by_claim: [
      { claim, invoices_count: 1, balance: '1980000.00', overdue: '1980000.00', max_days_overdue: 15 },
      { claim: null, invoices_count: 1, balance: '100000.00', overdue: '100000.00', max_days_overdue: 45 },
    ],
  }
}

function renderCard() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <InsurerStatementCard insurerId={3} />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('estado de cuenta por aseguradora (ASE-01)', () => {
  beforeEach(() => {
    permissions = ['claims.show']
    vi.restoreAllMocks()
  })

  it('pide el período propuesto y lo vuelve a pedir al cambiar las fechas', async () => {
    const spy = vi.spyOn(insurersApi, 'statement').mockResolvedValue(statement())
    renderCard()

    await screen.findByText('Saldo por siniestro')
    expect(spy).toHaveBeenCalledWith(3, defaultStatementPeriod())

    fireEvent.change(screen.getByLabelText('Desde'), { target: { value: '' } })
    await vi.waitFor(() => expect(spy).toHaveBeenLastCalledWith(3, { date_from: '', date_to: defaultStatementPeriod().date_to }))
  })

  it('muestra la antigüedad, el plazo de pago, el siniestro de cada factura y el saldo por siniestro', async () => {
    vi.spyOn(insurersApi, 'statement').mockResolvedValue(statement())
    renderCard()

    expect(await screen.findByText('Plazo de pago: 30 días')).toBeInTheDocument()
    expect(screen.getByText('1 a 30 días')).toBeInTheDocument()

    const pending = screen.getByRole('heading', { name: 'Facturas pendientes' }).closest('.card') as HTMLElement
    expect(within(pending).getByRole('link', { name: 'S-12345' })).toHaveAttribute('href', '/claims/9')
    expect(within(pending).getByText('POL-77')).toBeInTheDocument()

    const byClaim = screen.getByRole('heading', { name: 'Saldo por siniestro' }).closest('.card') as HTMLElement
    expect(within(byClaim).getByText('Sin siniestro')).toBeInTheDocument()
    expect(within(byClaim).getByText('45 días')).toBeInTheDocument()
  })

  it('sin permiso para ver siniestros, el siniestro no es un enlace', async () => {
    permissions = []
    vi.spyOn(insurersApi, 'statement').mockResolvedValue(statement())
    renderCard()

    await screen.findByText('Saldo por siniestro')
    expect(screen.queryByRole('link', { name: 'S-12345' })).not.toBeInTheDocument()
    expect(screen.getAllByText('S-12345').length).toBeGreaterThan(0)
  })
})

describe('contactos sugeridos en la gestión (ASE-02, regla 9)', () => {
  it('pone primero los de Facturación y no repite nombres', () => {
    const contact = (name: string, role: 'billing' | 'claims') => ({
      id: Math.random(),
      insurer_id: 3,
      name,
      role: { value: role, label: role },
      phone: null,
      email: null,
      is_primary: false,
      notes: null,
    })

    expect(collectionContacts({ contacts: [contact('Luis', 'claims'), contact('Marta', 'billing'), contact('Luis', 'billing')] })).toEqual(['Marta', 'Luis'])
  })
})
