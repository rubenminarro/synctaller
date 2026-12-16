import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { invoicesApi, type InvoiceHistoryEntry } from '@/features/invoices/api'
import { InvoiceHistoryCard } from '@/features/invoices/InvoiceHistory'

// Permisos del usuario de cada caso.
let permissions: string[] = []
vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: (permission: string) => permissions.includes(permission), user: { id: 1 } }) }))

function entry(overrides: Partial<InvoiceHistoryEntry> = {}): InvoiceHistoryEntry {
  return {
    id: 10,
    event: { value: 'updated', label: 'Modificado' },
    subject: { type: 'invoice', id: 7, label: 'Factura 001-001-0000007' },
    summary: 'Factura emitida con el número 001-001-0000007',
    changes: [{ field: 'status', label: 'Estado', old: 'Borrador', new: 'Emitida' }],
    user: { id: 2, name: 'Caja Uno' },
    created_at: '2026-12-16T10:00:00Z',
    ...overrides,
  }
}

function page(items: InvoiceHistoryEntry[], currentPage = 1, lastPage = 1) {
  return { items, pagination: { total: lastPage * 25, perPage: 25, currentPage, lastPage } }
}

function renderCard() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={queryClient}>
      <InvoiceHistoryCard invoice={{ id: 7 }} />
    </QueryClientProvider>,
  )
}

describe('historial de la factura (FAC-06)', () => {
  beforeEach(() => {
    permissions = []
    vi.restoreAllMocks()
  })

  it('sin el permiso no se muestra ni se pide', () => {
    const history = vi.spyOn(invoicesApi, 'history')
    renderCard()

    expect(screen.queryByText('Historial')).not.toBeInTheDocument()
    expect(history).not.toHaveBeenCalled()
  })

  it('se carga recién al abrirlo y muestra resumen, usuario y cambios', async () => {
    permissions = ['invoices.history']
    const history = vi.spyOn(invoicesApi, 'history').mockResolvedValue(
      page([entry(), entry({ id: 9, event: { value: 'created', label: 'Creado' }, summary: 'Factura creada como borrador', changes: [], user: null })]),
    )
    renderCard()

    expect(history).not.toHaveBeenCalled()
    await userEvent.click(screen.getByRole('button', { name: 'Ver historial' }))

    expect(await screen.findByText('Factura emitida con el número 001-001-0000007')).toBeInTheDocument()
    expect(history).toHaveBeenCalledWith(7, 1)
    expect(screen.getByText('Estado:')).toBeInTheDocument()
    expect(screen.getByText('Borrador → Emitida')).toBeInTheDocument()
    expect(screen.getByText(/· Caja Uno/)).toBeInTheDocument()
    // Un registro sin usuario es del sistema.
    expect(screen.getByText(/· Sistema/)).toBeInTheDocument()
  })

  it('pasa de página', async () => {
    permissions = ['invoices.history']
    const history = vi
      .spyOn(invoicesApi, 'history')
      .mockImplementation(async (_id, current) => page([entry({ id: 100 - current, summary: `Registro de la página ${current}` })], current, 2))
    renderCard()

    await userEvent.click(screen.getByRole('button', { name: 'Ver historial' }))
    expect(await screen.findByText('Registro de la página 1')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: '2' }))
    expect(await screen.findByText('Registro de la página 2')).toBeInTheDocument()
    expect(history).toHaveBeenLastCalledWith(7, 2)
  })

  it('sin registros avisa', async () => {
    permissions = ['invoices.history']
    vi.spyOn(invoicesApi, 'history').mockResolvedValue(page([]))
    renderCard()

    await userEvent.click(screen.getByRole('button', { name: 'Ver historial' }))
    expect(await screen.findByText('Sin registros')).toBeInTheDocument()
  })
})
