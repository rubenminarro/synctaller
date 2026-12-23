import { QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { insurersApi } from '@/features/insurers/api'
import { reportParams, reportsApi, type InsurersReport, type InsurersReportMetrics } from '@/features/reports/api'
import { ReportsPage } from '@/features/reports/ReportsPage'
import { queryClient } from '@/lib/queryClient'

const permissions = { list: [] as string[] }
vi.mock('@/features/auth/useAuth', () => ({
  useAuth: () => ({ can: (permission: string) => permissions.list.includes(permission), user: { id: 1 } }),
}))

const metrics: InsurersReportMetrics = {
  claims_count: 2,
  open_claims_count: 1,
  closed_claims_count: 0,
  cancelled_claims_count: 1,
  budgeted_insurer: '2600000.00',
  authorized_total: '1800000.00',
  authorized_percentage: '69.23',
  authorization_difference: '800000.00',
  invoiced_insurer: '1980000.00',
  collected_insurer: '0.00',
  balance_insurer: '1980000.00',
  authorization_measured_count: 0,
  authorization_without_data_count: 1,
  authorization_average_days: null,
  authorization_min_days: null,
  authorization_max_days: null,
  collection_measured_count: 0,
  collection_average_days: null,
  unsettled_invoices_count: 1,
  unsettled_max_days_overdue: 15,
}

const insurer = { insurer_id: 4, insurer_code: 'ASE-000004', insurer_name: 'Seguros del Sur S.A.', insurer_status: 'Activa', payment_term_days: null }

const report: InsurersReport = {
  period: { date_from: '2026-12-01', date_to: '2026-12-31' },
  totals: { insurers_count: 1, ...metrics },
  insurers: [{ ...insurer, ...metrics }],
  rejection_reasons: [{ reason: 'pre_existing_damage', reason_label: 'Daño preexistente', lines_count: 1, budgeted_total: '600000.00' }],
  rejection_reasons_by_insurer: [
    { insurer_id: 4, insurer_name: 'Seguros del Sur S.A.', reason: 'pre_existing_damage', reason_label: 'Daño preexistente', lines_count: 1, budgeted_total: '600000.00' },
  ],
  receivables_as_of_today: {
    as_of: '2026-12-23',
    totals: {
      invoices_count: 1,
      balance: '1980000.00',
      overdue: '1980000.00',
      not_overdue: '0.00',
      days_1_30: '1980000.00',
      days_31_60: '0.00',
      days_61_90: '0.00',
      days_over_90: '0.00',
    },
    insurers: [
      {
        ...insurer,
        invoices_count: 1,
        balance: '1980000.00',
        overdue: '1980000.00',
        not_overdue: '0.00',
        days_1_30: '1980000.00',
        days_31_60: '0.00',
        days_61_90: '0.00',
        days_over_90: '0.00',
        max_days_overdue: 15,
      },
    ],
  },
}

const economics = {
  work_orders_count: 1,
  sale_total: '2770000.00',
  cost_total: '604000.00',
  gross_margin: '2166000.00',
  margin_percentage: '78.19',
  without_closing_count: 0,
  incomplete_cost_count: 1,
}

function renderPage() {
  render(
    <MemoryRouter initialEntries={['/reports?report=insurers']}>
      <QueryClientProvider client={queryClient}>
        <ReportsPage />
      </QueryClientProvider>
    </MemoryRouter>,
  )
}

describe('Reporte de aseguradoras (ASE-03)', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    queryClient.clear()
    permissions.list = ['reports.insurers', 'insurers.index', 'insurers.show']
    vi.spyOn(insurersApi, 'list').mockResolvedValue({
      items: [{ id: 4, code: 'ASE-000004', client: { display_name: 'Seguros del Sur S.A.' } }] as never,
      pagination: { total: 1, perPage: 100, currentPage: 1, lastPage: 1 },
    })
  })

  it('pide el período y la aseguradora, sin estado', () => {
    const filters = {
      date_from: '2026-12-01',
      date_to: '2026-12-31',
      group_by: 'day' as const,
      recipient_type: '' as const,
      client_id: null,
      insurer_id: '4',
      status: 'open' as const,
      settlement_view: 'pending' as const,
      bank_account_id: '',
      card_processor_id: '',
      method: '' as const,
      sign: '' as const,
    }
    expect(reportParams('insurers', filters)).toEqual({ date_from: '2026-12-01', date_to: '2026-12-31', insurer_id: 4 })
  })

  it('muestra lo que calcula el backend, "sin dato" y nada de rentabilidad sin el bloque', async () => {
    const spy = vi.spyOn(reportsApi, 'insurers').mockResolvedValue(report)
    renderPage()

    expect((await screen.findAllByRole('link', { name: 'Seguros del Sur S.A.' }))[0]).toHaveAttribute('href', '/insurers/4')
    expect(screen.getAllByText('sin dato').length).toBeGreaterThan(0)
    expect(screen.getByText('30 días (predeterminado)')).toBeInTheDocument()
    expect(screen.getAllByText('Daño preexistente')).toHaveLength(2)
    expect(screen.getByText(/Cuentas por cobrar a hoy/)).toBeInTheDocument()
    expect(screen.queryByText(/Rentabilidad de las OT/)).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Estado')).not.toBeInTheDocument()

    await userEvent.selectOptions(await screen.findByLabelText('Aseguradora'), '4')
    expect(spy).toHaveBeenLastCalledWith({ insurer_id: 4 })
  })

  it('muestra la rentabilidad cuando el backend la manda (con work-orders.view-economics)', async () => {
    vi.spyOn(reportsApi, 'insurers').mockResolvedValue({ ...report, profitability: { totals: economics, insurers: [{ insurer_id: 4, insurer_name: 'Seguros del Sur S.A.', ...economics }] } })
    renderPage()

    expect(await screen.findByText('Rentabilidad de las OT (sin IVA)')).toBeInTheDocument()
    expect(screen.getByText(/la rentabilidad de la OT entera/)).toBeInTheDocument()
  })
})
