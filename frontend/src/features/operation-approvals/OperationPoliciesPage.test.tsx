import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import { operationPoliciesApi, type OperationPolicy } from '@/features/operation-approvals/api'
import { OperationPoliciesPage } from '@/features/operation-approvals/OperationPoliciesPage'

vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: () => true }) }))

function policy(value: OperationPolicy['operation']['value'], label: string, available = true): OperationPolicy {
  return {
    operation: { value, label },
    available,
    mode: { value: 'none', label: 'Sin aprobación' },
    min_amount: null,
    min_age_days: null,
    approvers_count: available ? 2 : 0,
    updated_at: null,
    updated_by: null,
  }
}

function renderPage() {
  vi.spyOn(operationPoliciesApi, 'list').mockResolvedValue([
    policy('payment_cancel', 'Anular un pago'),
    policy('client_refund', 'Devolver dinero', false),
  ])
  const update = vi.spyOn(operationPoliciesApi, 'update').mockResolvedValue(policy('payment_cancel', 'Anular un pago'))

  render(
    <QueryClientProvider client={new QueryClient()}>
      <OperationPoliciesPage />
    </QueryClientProvider>,
  )

  return update
}

describe('OperationPoliciesPage (SEG-04)', () => {
  it('las operaciones de la Fase 2 se muestran sin poder configurarse', async () => {
    renderPage()

    const refund = (await screen.findByText('Devolver dinero')).closest('.list-group-item') as HTMLElement
    expect(within(refund).getByText('Disponible con la Fase 2')).toBeInTheDocument()
    expect(within(refund).queryByRole('button', { name: 'Guardar' })).not.toBeInTheDocument()
    expect(screen.getAllByRole('button', { name: 'Guardar' })).toHaveLength(1)
  })

  it('guarda el modo y los umbrales; un umbral vacío va en null', async () => {
    const update = renderPage()
    const user = userEvent.setup()

    await user.selectOptions(await screen.findByLabelText('Aprobación'), 'second_user')
    await user.type(screen.getByLabelText('Desde Gs.'), '500000')
    await user.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(update).toHaveBeenCalledWith('payment_cancel', { mode: 'second_user', min_amount: 500000, min_age_days: null })
  })
})
