import { describe, expect, it, vi } from 'vitest'
import { cancellationMessage, postCancellation, type OperationApproval } from '@/features/operation-approvals/api'
import * as api from '@/services/api'

vi.mock('@/services/api', async (importOriginal) => ({ ...(await importOriginal<typeof api>()), postWithStatus: vi.fn() }))

const approval = { id: 9, status: { value: 'pending', label: 'Pendiente' } } as OperationApproval

describe('postCancellation (SEG-04)', () => {
  it('con 200 devuelve el documento anulado', async () => {
    vi.mocked(api.postWithStatus).mockResolvedValue({ status: 200, data: { id: 3 } })

    const outcome = await postCancellation<{ id: number }>('/payments/3/cancel', { reason: 'Mal cargado', reason_code: null })

    expect(api.postWithStatus).toHaveBeenCalledWith('/payments/3/cancel', { reason: 'Mal cargado', reason_code: null })
    expect(outcome).toEqual({ pending: false, data: { id: 3 } })
    expect(cancellationMessage(outcome, 'Pago anulado.')).toBe('Pago anulado.')
  })

  it('con 202 devuelve la solicitud pendiente de aprobación', async () => {
    vi.mocked(api.postWithStatus).mockResolvedValue({ status: 202, data: approval })

    const outcome = await postCancellation('/payments/3/cancel', { reason: 'Mal cargado', reason_code: null })

    expect(outcome).toEqual({ pending: true, approval })
    expect(cancellationMessage(outcome, 'Pago anulado.')).toMatch(/pendiente de aprobación/)
  })
})
