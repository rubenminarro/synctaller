import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import { establishmentsApi, expiryText, invoiceStampsApi, type InvoiceStamp } from '@/features/invoice-stamps/api'
import { InvoiceStampsPage } from '@/features/invoice-stamps/InvoiceStampsPage'

vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: () => true, user: { id: 1 } }) }))

const stamp: InvoiceStamp = {
  id: 3,
  stamp_number: '12345678',
  establishment: '001',
  expedition_point: '001',
  establishment_detail: null,
  valid_from: '2026-01-01',
  valid_until: '2027-01-05',
  next_number: 851,
  next_invoice_number: '001-001-0000851',
  first_number: 1,
  last_number: 1000,
  last_used_number: 850,
  available_numbers: 150,
  usage_percent: 85,
  days_to_expiry: 21,
  alerts: { expiry: true, usage: true },
  is_active: true,
  is_valid_today: true,
  created_at: '2026-01-01T10:00:00-03:00',
  updated_at: '2026-01-01T10:00:00-03:00',
}

function renderPage(stamps: InvoiceStamp[]) {
  vi.spyOn(invoiceStampsApi, 'list').mockResolvedValue(stamps)
  vi.spyOn(establishmentsApi, 'list').mockResolvedValue([])
  const update = vi.spyOn(invoiceStampsApi, 'update').mockResolvedValue(stamps[0])

  render(
    <QueryClientProvider client={new QueryClient()}>
      <InvoiceStampsPage />
    </QueryClientProvider>,
  )

  return update
}

describe('expiryText', () => {
  it('días al vencimiento, el último día y vencido', () => {
    expect(expiryText(21)).toBe('Vence en 21 días')
    expect(expiryText(1)).toBe('Vence en 1 día')
    expect(expiryText(0)).toBe('Vence hoy')
    expect(expiryText(-3)).toBe('Venció hace 3 días')
  })
})

describe('InvoiceStampsPage (FAC-02)', () => {
  it('muestra los datos de uso con las marcas que calcula el backend', async () => {
    renderPage([stamp])

    const row = (await screen.findByText('12345678')).closest('tr') as HTMLElement
    expect(within(row).getByText('850')).toBeInTheDocument()
    expect(within(row).getByText('150')).toBeInTheDocument()
    expect(within(row).getByText('Por agotarse')).toBeInTheDocument()
    expect(within(row).getByText('Por vencer')).toBeInTheDocument()
  })

  it('sin número final no hay disponibles ni marcas', async () => {
    renderPage([{ ...stamp, last_number: null, available_numbers: null, usage_percent: null, alerts: { expiry: false, usage: false } }])

    const row = (await screen.findByText('12345678')).closest('tr') as HTMLElement
    expect(within(row).getByText('Sin número final')).toBeInTheDocument()
    expect(within(row).queryByText('Por agotarse')).not.toBeInTheDocument()
    expect(within(row).queryByText('Por vencer')).not.toBeInTheDocument()
  })

  it('muestra el nombre del establecimiento registrado (FAC-08)', async () => {
    renderPage([{ ...stamp, establishment: '002', establishment_detail: { id: 1, name: 'Sucursal San Lorenzo', address: 'Ruta 2 Km 15', city: null } }])

    const row = (await screen.findByText('12345678')).closest('tr') as HTMLElement
    expect(within(row).getByText('Sucursal San Lorenzo')).toBeInTheDocument()
  })

  it('la edición envía el número final, y vacío va en null', async () => {
    const update = renderPage([stamp])
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Editar timbrado 12345678' }))
    const field = screen.getByLabelText('Número final')
    expect(field).toHaveValue(1000)

    await user.clear(field)
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(update).toHaveBeenCalledWith(3, { valid_until: '2027-01-05', last_number: null, is_active: true })
  })
})
