import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import { advanceInvoiceInput, advanceInvoicesApi, type Invoice } from '@/features/invoices/api'
import { AdvanceInvoiceModal } from '@/features/invoices/WorkOrderAdvances'

describe('advanceInvoiceInput (COB-08)', () => {
  it('arma el cuerpo con el importe entero y sin tasa ni descripción vacías', () => {
    expect(advanceInvoiceInput({ clientId: '3', amount: '110000', taxRate: '', description: '  ' })).toEqual({
      client_id: 3,
      amount: 110000,
      tax_rate: null,
      description: null,
    })
    expect(advanceInvoiceInput({ clientId: '3', amount: '21000', taxRate: '5', description: ' Seña de chapería ' })).toEqual({
      client_id: 3,
      amount: 21000,
      tax_rate: 5,
      description: 'Seña de chapería',
    })
  })
})

describe('AdvanceInvoiceModal', () => {
  it('con un solo responsable lo elige y manda el anticipo de la OT', async () => {
    const user = userEvent.setup()
    const create = vi.spyOn(advanceInvoicesApi, 'create').mockResolvedValue({ id: 40 } as Invoice)
    render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { mutations: { retry: false } } })}>
        <MemoryRouter>
          <AdvanceInvoiceModal workOrder={{ id: 8, code: 'OT-000008' }} clients={[{ id: 3, name: 'Ana Gómez' }]} onClose={() => {}} />
        </MemoryRouter>
      </QueryClientProvider>,
    )

    expect(screen.getByLabelText(/Cliente/)).toHaveValue('3')
    await user.type(screen.getByLabelText(/Importe/), '110000')
    await user.click(screen.getByRole('button', { name: 'Generar borrador' }))

    expect(create).toHaveBeenCalledWith(8, { client_id: 3, amount: 110000, tax_rate: null, description: null })
  })
})
