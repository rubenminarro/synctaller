import { QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { bankAccountsApi, type BankAccount } from '@/features/bank-accounts/api'
import { cardProcessorsApi } from '@/features/card-processors/api'
import {
  reportsApi,
  type SettlementsDifferencesReport,
  type SettlementsFeesReport,
  type SettlementsPendingReport,
} from '@/features/reports/api'
import { ReportsPage } from '@/features/reports/ReportsPage'
import { queryClient } from '@/lib/queryClient'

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

const page = <T,>(items: T[]) => ({
  items,
  pagination: { total: items.length, perPage: 100, currentPage: 1, lastPage: 1 },
})

const pending: SettlementsPendingReport = {
  as_of: '2026-12-21',
  totals: {
    unsettled_count: 2,
    unsettled_amount: '1300000.00',
    awaiting_approval_count: 0,
    awaiting_approval_amount: '0.00',
    rejected_count: 1,
    rejected_amount: '30000.00',
    unreconciled_count: 1,
    unreconciled_amount: '1570500.00',
    unregistered_count: 1,
    unregistered_amount: '350000.00',
  },
  unsettled_by_age: [
    { age: 'days_0_7', age_label: 'Hasta 7 días', count: 1, amount: '300000.00' },
    { age: 'days_8_15', age_label: 'De 8 a 15 días', count: 0, amount: '0.00' },
    { age: 'days_16_30', age_label: 'De 16 a 30 días', count: 0, amount: '0.00' },
    { age: 'days_over_30', age_label: 'Más de 30 días', count: 1, amount: '1000000.00' },
  ],
  unsettled_by_method: [{ method: 'check', method_label: 'Cheque', count: 1, amount: '1000000.00' }],
  unsettled: [
    {
      type: 'payment',
      type_label: 'Cobro',
      id: 5,
      method: 'check',
      method_label: 'Cheque',
      code: 'REC-000012',
      reference: 'CH-1',
      payer: 'Aseguradora Sur',
      invoice_id: 40,
      invoice_number: '001-001-0000040',
      invoices_count: 1,
      date: '2026-11-17',
      amount: '1000000.00',
      pending_days: 34,
    },
    {
      type: 'payment_batch',
      type_label: 'Lote de pago',
      id: 2,
      method: 'transfer',
      method_label: 'Transferencia',
      code: 'LOT-000002',
      reference: 'TRF-9',
      payer: 'Aseguradora Norte',
      invoice_id: null,
      invoice_number: null,
      invoices_count: 3,
      date: '2026-12-20',
      amount: '300000.00',
      pending_days: 1,
    },
  ],
  awaiting_approval: [],
  rejected: [
    {
      type: 'payment',
      type_label: 'Cheque',
      id: 9,
      payment_id: 11,
      payment_batch_id: null,
      code: 'REC-000020',
      payer: 'Juan Pérez',
      bank_account_name: 'Itaú corriente',
      amount: '30000.00',
      rejected_on: '2026-12-18',
      rejected_by: 'Ana Caja',
      rejection_reason: 'Cheque sin fondos',
      days_since_rejection: 3,
    },
  ],
  unreconciled_by_account: [
    {
      bank_account_id: 3,
      bank_account_name: 'Itaú corriente',
      count: 1,
      amount: '1570500.00',
      oldest_credited_on: '2026-11-12',
      last_reconciled_until: null,
    },
  ],
  unreconciled: [
    {
      type: 'card_settlement',
      type_label: 'Liquidación de tarjeta',
      id: 4,
      code: '001-001-0000123',
      reference: null,
      payer: 'Bancard',
      payment_batch_id: null,
      bank_account_id: 3,
      bank_account_name: 'Itaú corriente',
      credited_on: '2026-11-12',
      amount: '1570500.00',
      days_unreconciled: 39,
    },
  ],
  unregistered_lines: [
    {
      id: 8,
      bank_reconciliation_id: 6,
      bank_account_name: 'Itaú corriente',
      reconciliation_period: '2026-11-01 a 2026-11-30',
      reconciliation_status: 'closed',
      reconciliation_status_label: 'Cerrada',
      statement_date: '2026-11-25',
      description: 'Crédito sin identificar',
      amount: '350000.00',
    },
  ],
}

const fees: SettlementsFeesReport = {
  period: { date_from: '2026-11-01', date_to: '2026-11-30' },
  totals: {
    card_settlements_count: 1,
    gross_amount: '3200000.00',
    commission_amount: '160000.00',
    commission_vat_amount: '14545.00',
    vat_withholding_amount: '29091.00',
    income_withholding_amount: '29091.00',
    bank_charges_count: 1,
    bank_charges: '25000.00',
  },
  by_processor: [],
  card_settlements: [],
  bank_charges_by_account: [],
  bank_charges_detail: [],
}

const differences: SettlementsDifferencesReport = {
  period: { date_from: '2026-12-01', date_to: '2026-12-31' },
  totals: {
    differences_count: 1,
    positive_count: 0,
    positive_amount: '0.00',
    negative_count: 1,
    negative_amount: '-5000.00',
    net_amount: '-5000.00',
  },
  by_type: [{ type: 'payment_settlement', type_label: 'Transferencia o cheque', differences_count: 1, difference_amount: '-5000.00' }],
  differences: [
    {
      id: 7,
      credited_on: '2026-12-05',
      type: 'payment_settlement',
      type_label: 'Transferencia',
      code: 'REC-000030',
      reference: 'OP-1',
      payer: 'Aseguradora Sur',
      bank_account_name: 'Itaú corriente',
      expected_amount: '1200000.00',
      credited_amount: '1170000.00',
      bank_charges: '25000.00',
      difference_amount: '-5000.00',
      difference_reason: 'La aseguradora descontó una tasa',
      status: 'confirmed',
      status_label: 'Acreditada',
      requested_by: 'Ana Caja',
      approved_by: 'Admin',
    },
  ],
}

function renderPage(url = '/reports?report=settlements') {
  render(
    <MemoryRouter initialEntries={[url]}>
      <QueryClientProvider client={queryClient}>
        <ReportsPage />
      </QueryClientProvider>
    </MemoryRouter>,
  )
}

describe('Reporte de acreditaciones (CON-05)', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    queryClient.clear()
    permissions.list = ['reports.settlements', 'bank-accounts.index', 'card-processors.index', 'invoices.show', 'payment-batches.show']
    vi.spyOn(bankAccountsApi, 'list').mockResolvedValue(page([account]))
    vi.spyOn(cardProcessorsApi, 'list').mockResolvedValue(page([]))
  })

  it('muestra los pendientes del backend, sin período, con enlaces y el filtro de cuenta y medio', async () => {
    const spy = vi.spyOn(reportsApi, 'settlementsPending').mockResolvedValue(pending)
    renderPage()

    expect(await screen.findByText('Al 21/12/2026', { exact: false })).toBeInTheDocument()
    expect(screen.queryByLabelText('Desde')).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'REC-000012' })).toHaveAttribute('href', '/invoices/40')
    expect(screen.getByRole('link', { name: 'LOT-000002' })).toHaveAttribute('href', '/payment-batches/2')
    expect(screen.getByText('Cheque sin fondos')).toBeInTheDocument()
    expect(screen.getByText('Crédito sin identificar')).toBeInTheDocument()
    const age = screen.getByText('Más de 30 días').closest('.card')!
    expect(within(age as HTMLElement).getByText(/1\.000\.000/)).toBeInTheDocument()
    // Sin permiso de conciliaciones, la cuenta no es un enlace.
    expect(screen.queryByRole('link', { name: 'Itaú corriente' })).not.toBeInTheDocument()

    await userEvent.selectOptions(await screen.findByLabelText('Cuenta'), '3')
    await userEvent.selectOptions(screen.getByLabelText('Medio'), 'check')
    expect(spy).toHaveBeenLastCalledWith({ bank_account_id: 3, method: 'check' })
  })

  it('cambia a comisiones y diferencias con su período, sus filtros y la vista de la URL', async () => {
    vi.spyOn(reportsApi, 'settlementsPending').mockResolvedValue(pending)
    const feesSpy = vi.spyOn(reportsApi, 'settlementsFees').mockResolvedValue(fees)
    const differencesSpy = vi.spyOn(reportsApi, 'settlementsDifferences').mockResolvedValue(differences)
    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: 'Comisiones y gastos' }))
    expect(await screen.findByText(/14\.545/)).toBeInTheDocument()
    expect(screen.getByLabelText('Desde')).toBeInTheDocument()
    expect(screen.getByLabelText('Procesadora')).toBeInTheDocument()
    expect(feesSpy).toHaveBeenLastCalledWith({})

    await userEvent.click(screen.getByRole('button', { name: 'Diferencias' }))
    expect(await screen.findByText('La aseguradora descontó una tasa')).toBeInTheDocument()
    expect(screen.getByText(/aprobó Admin/)).toBeInTheDocument()
    await userEvent.selectOptions(screen.getByLabelText('Signo'), 'negative')
    expect(differencesSpy).toHaveBeenLastCalledWith({ sign: 'negative' })
  })

  it('abre la vista pedida en la URL y descarga la ruta de esa vista', async () => {
    const differencesSpy = vi.spyOn(reportsApi, 'settlementsDifferences').mockResolvedValue(differences)
    const download = vi.spyOn(reportsApi, 'download').mockResolvedValue(undefined)
    renderPage('/reports?report=settlements&view=differences')

    expect(await screen.findByText('La aseguradora descontó una tasa')).toBeInTheDocument()
    expect(differencesSpy).toHaveBeenCalled()
    await userEvent.click(screen.getByRole('button', { name: 'CSV' }))
    expect(download).toHaveBeenCalledWith('settlements/differences', 'csv', {})
  })

  it('sin el permiso no muestra la pestaña', async () => {
    permissions.list = ['reports.sales']
    vi.spyOn(reportsApi, 'sales').mockReturnValue(new Promise(() => {}))
    renderPage()

    expect(screen.queryByRole('tab', { name: 'Acreditaciones' })).not.toBeInTheDocument()
  })
})
