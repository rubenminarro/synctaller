import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { insurersApi, type Insurer } from '@/features/insurers/api'
import { BillingNotificationsCard } from '@/features/insurers/InsurerDetailPage'

let allowed = true
vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: () => allowed }) }))

const insurer = {
  id: 4,
  status: { value: 'active', label: 'Activa' },
  notify_invoice_due_soon: true,
  notify_invoice_overdue: false,
  billing_recipient: { name: 'Pedro Ortiz', email: 'cobros@example.com', source: 'contact' },
} as Insurer

function renderCard(value: Insurer = insurer) {
  const queryClient = new QueryClient({ defaultOptions: { mutations: { retry: false }, queries: { retry: false } } })
  return render(
    <QueryClientProvider client={queryClient}>
      <BillingNotificationsCard insurer={value} />
    </QueryClientProvider>,
  )
}

describe('BillingNotificationsCard', () => {
  beforeEach(() => {
    allowed = true
    vi.restoreAllMocks()
  })

  it('muestra cada aviso con su estado y el destinatario que informa el backend', () => {
    renderCard()

    expect(screen.getByLabelText('Factura por vencer')).toBeChecked()
    expect(screen.getByLabelText('Factura vencida')).not.toBeChecked()
    expect(screen.getByText('cobros@example.com')).toBeInTheDocument()
    expect(screen.getByText(/Pedro Ortiz, contacto de Facturación/)).toBeInTheDocument()
  })

  it('cambia solo el aviso tocado', async () => {
    const user = userEvent.setup()
    const update = vi.spyOn(insurersApi, 'setNotifications').mockResolvedValue({ ...insurer, notify_invoice_overdue: true })
    renderCard()

    await user.click(screen.getByLabelText('Factura vencida'))

    expect(update).toHaveBeenCalledWith(4, { notify_invoice_overdue: true })
  })

  it('advierte si está inactiva o sin email de facturación; sin permiso no deja cambiarlos', () => {
    allowed = false
    renderCard({ ...insurer, status: { value: 'inactive', label: 'Inactiva' }, billing_recipient: null })

    expect(screen.getByText(/está inactiva/)).toBeInTheDocument()
    expect(screen.getByText(/no tiene email de facturación/)).toBeInTheDocument()
    expect(screen.getByLabelText('Factura por vencer')).toBeDisabled()
    expect(screen.getByLabelText('Factura vencida')).toBeDisabled()
  })
})
