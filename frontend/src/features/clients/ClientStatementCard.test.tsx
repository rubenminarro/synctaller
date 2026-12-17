import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import {
  clientsApi,
  defaultStatementPeriod,
  statementParams,
  type ClientStatement,
} from '@/features/clients/api'
import { ClientStatementCard } from '@/features/clients/ClientStatementCard'

let permissions: string[] = []
vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: (permission: string) => permissions.includes(permission) }) }))

function statement(overrides: Partial<ClientStatement> = {}): ClientStatement {
  return {
    client: { id: 5, display_name: 'Ana Gómez', document_number: '1234567', address: null, phone: '0981', email: 'ana@example.com' },
    from: '2026-09-17',
    to: '2026-12-17',
    as_of: '2026-12-17',
    summary: { balance: '160000.00', overdue: '60000.00', pending_invoices_count: 2, oldest_due_date: '2026-11-27', max_days_overdue: 20 },
    opening_balance: '100000.00',
    movements: [
      {
        date: '2026-11-07',
        type: 'payment',
        document_id: 3,
        document_number: 'REC-000003',
        invoice_id: 8,
        invoice_number: '001-001-0000008',
        description: 'Pago REC-000003 en efectivo de la factura 001-001-0000008',
        debit: '0.00',
        credit: '40000.00',
        balance: '60000.00',
      },
    ],
    total_debit: '0.00',
    total_credit: '40000.00',
    closing_balance: '60000.00',
    pending_invoices: [
      {
        invoice_id: 8,
        number: '001-001-0000008',
        issue_date: '2026-10-28',
        condition: 'Crédito',
        due_date: '2026-11-27',
        days_overdue: 20,
        work_order_code: 'OT-000004',
        claim_code: null,
        total: '100000.00',
        paid_total: '40000.00',
        credited_total: '0.00',
        withheld_total: '0.00',
        balance: '60000.00',
      },
    ],
    ...overrides,
  }
}

function renderCard() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <ClientStatementCard clientId={5} />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('período del estado de cuenta (COB-05, P-2)', () => {
  it('propone los últimos 3 meses hasta hoy, en fecha local', () => {
    expect(defaultStatementPeriod(new Date(2026, 11, 17, 23, 30))).toEqual({ date_from: '2026-09-17', date_to: '2026-12-17' })
  })

  it('si el día no existe en el mes de inicio, toma el último de ese mes', () => {
    expect(defaultStatementPeriod(new Date(2026, 4, 31))).toEqual({ date_from: '2026-02-28', date_to: '2026-05-31' })
    expect(defaultStatementPeriod(new Date(2027, 0, 15))).toEqual({ date_from: '2026-10-15', date_to: '2027-01-15' })
  })

  it('no envía las fechas vacías', () => {
    expect(statementParams({ date_from: '', date_to: '2026-12-17' })).toEqual({ date_to: '2026-12-17' })
    expect(statementParams({ date_from: '', date_to: '' })).toEqual({})
  })
})

describe('tarjeta del estado de cuenta (COB-05)', () => {
  beforeEach(() => {
    permissions = []
    vi.restoreAllMocks()
  })

  it('pide el período propuesto y muestra lo que calcula la API', async () => {
    const spy = vi.spyOn(clientsApi, 'statement').mockResolvedValue(statement())
    renderCard()

    expect(spy).toHaveBeenCalledWith(5, defaultStatementPeriod())
    expect(await screen.findByText('Vencido')).toBeInTheDocument()
    expect(screen.getByText('Gs. 160.000')).toBeInTheDocument()
    expect(
      screen.getByText((_, element) => element?.tagName === 'SPAN' && element.textContent === 'Saldo anterior: Gs. 100.000 · Saldo final: Gs. 60.000'),
    ).toBeInTheDocument()
    expect(screen.getByText('Pago REC-000003 en efectivo de la factura 001-001-0000008')).toBeInTheDocument()
    expect(screen.getByText('20 días', { selector: 'span' })).toBeInTheDocument()
    // Sin `invoices.show`, el número de factura no es un enlace.
    expect(screen.queryByRole('link', { name: '001-001-0000008' })).not.toBeInTheDocument()
  })

  it('con invoices.show, las facturas enlazan a su detalle', async () => {
    permissions = ['invoices.show']
    vi.spyOn(clientsApi, 'statement').mockResolvedValue(statement())
    renderCard()

    const table = (await screen.findByText('Facturas pendientes', { selector: 'h3' })).closest('.card') as HTMLElement
    expect(within(table).getByRole('link', { name: '001-001-0000008' })).toHaveAttribute('href', '/invoices/8')
  })

  it('al cambiar el período lo vuelve a pedir y descarga con el mismo período', async () => {
    const spy = vi.spyOn(clientsApi, 'statement').mockResolvedValue(statement())
    const download = vi.spyOn(clientsApi, 'downloadStatement').mockResolvedValue()
    renderCard()
    await screen.findByText('Vencido')

    fireEvent.change(screen.getByLabelText('Desde'), { target: { value: '' } })
    expect(spy).toHaveBeenLastCalledWith(5, { date_from: '', date_to: defaultStatementPeriod().date_to })

    await userEvent.click(screen.getByRole('button', { name: 'PDF' }))
    expect(download).toHaveBeenCalledWith(5, 'pdf', { date_from: '', date_to: defaultStatementPeriod().date_to })
  })
})
