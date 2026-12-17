import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { Claim } from '@/features/claims/api'
import { claimsApi } from '@/features/claims/api'
import { ClaimStageCard } from '@/features/claims/ClaimStageCard'
import { ClaimStageModal } from '@/features/claims/ClaimStageForms'
import {
  EMPTY_CLAIM_STAGE,
  claimStageFormValues,
  claimStagesApi,
  claimStageUpdateInput,
  newClaimStageInput,
  type ClaimStageEvent,
  type ClaimStages,
} from '@/features/claims/stages'

let permissions: string[] = []
vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: (permission: string) => permissions.includes(permission) }) }))

function renderWithQuery(ui: React.ReactElement) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={queryClient}>{ui}</QueryClientProvider>)
}

function stageEvent(overrides: Partial<ClaimStageEvent> = {}): ClaimStageEvent {
  return {
    id: 4,
    claim_id: 1,
    stage: { value: 'inspection', label: 'Inspección del perito' },
    started_at: '2026-12-15T09:00:00-03:00',
    ended_at: null,
    end_reason: null,
    is_open: true,
    days: 2,
    assigned_to: { id: 3, name: 'Jefe Taller' },
    waiting_on: { value: 'adjuster', label: 'Perito' },
    next_follow_up_date: '2026-12-16',
    follow_up_overdue: true,
    notes: 'Llamar al perito',
    documents: [
      { id: 8, type: { value: 'adjuster_report', label: 'Informe del perito' }, original_name: 'informe.pdf', deleted: false },
      { id: 9, type: { value: 'photo', label: 'Foto' }, original_name: 'vieja.jpg', deleted: true },
    ],
    ...overrides,
  }
}

function stages(overrides: Partial<ClaimStages> = {}): ClaimStages {
  const current = stageEvent()
  return {
    claim_status: { value: 'open', label: 'Abierto' },
    current,
    suggested_stage: { value: 'quote', label: 'Presupuesto' },
    stage_mismatch: true,
    follow_up_overdue: true,
    events: [current],
    ...overrides,
  }
}

const claim = { id: 1, status: { value: 'open', label: 'Abierto' } } as Claim

describe('claim stage inputs', () => {
  it('leaves out the empty start and assignee and sends nulls for the optional fields', () => {
    expect(newClaimStageInput({ ...EMPTY_CLAIM_STAGE, stage: 'quote', notes: '  ' })).toEqual({
      stage: 'quote',
      waiting_on: null,
      next_follow_up_date: null,
      notes: null,
      document_ids: [],
    })

    expect(
      newClaimStageInput({
        stage: 'other',
        started_at: '2026-12-17T08:30',
        assigned_to: '3',
        waiting_on: 'owner',
        next_follow_up_date: '2026-12-20',
        notes: ' Viaja ',
        document_ids: [8],
      }),
    ).toEqual({ stage: 'other', started_at: '2026-12-17T08:30', assigned_to: 3, waiting_on: 'owner', next_follow_up_date: '2026-12-20', notes: 'Viaja', document_ids: [8] })
  })

  it('edits only the editable fields and drops the deleted documents', () => {
    const values = claimStageFormValues(stageEvent())
    expect(values.document_ids).toEqual([8])
    expect(claimStageUpdateInput(values)).toEqual({ assigned_to: 3, waiting_on: 'adjuster', next_follow_up_date: '2026-12-16', notes: 'Llamar al perito', document_ids: [8] })
  })
})

describe('ClaimStageModal', () => {
  beforeEach(() => {
    permissions = ['claim-documents.index']
    vi.restoreAllMocks()
    vi.spyOn(claimStagesApi, 'assignees').mockResolvedValue([{ id: 3, name: 'Jefe Taller' }])
    vi.spyOn(claimsApi, 'documents').mockResolvedValue([
      { id: 8, claim_id: 1, insurer_authorization_id: null, type: { value: 'adjuster_report', label: 'Informe del perito' }, original_name: 'informe.pdf', mime: 'application/pdf', size: 10, sha256: 'x', notes: null, created_at: '2026-12-15' },
    ])
  })

  it('registers the suggested stage with the chosen documents', async () => {
    const create = vi.spyOn(claimStagesApi, 'create').mockResolvedValue(stageEvent())
    const onClose = vi.fn()
    renderWithQuery(<ClaimStageModal claimId={1} initialStage="quote" onClose={onClose} />)

    expect(screen.getByLabelText(/Etapa/)).toHaveValue('quote')
    await userEvent.click(await screen.findByLabelText(/informe\.pdf/))
    await userEvent.click(screen.getByRole('button', { name: 'Registrar etapa' }))

    await waitFor(() => expect(create).toHaveBeenCalledWith(1, { stage: 'quote', waiting_on: null, next_follow_up_date: null, notes: null, document_ids: [8] }))
    expect(onClose).toHaveBeenCalled()
  })

  it('marks the notes as required for the "other" stage and hides stage and start when editing', async () => {
    const { unmount } = renderWithQuery(<ClaimStageModal claimId={1} initialStage="other" onClose={vi.fn()} />)
    expect(screen.getByLabelText(/Notas/)).toBeRequired()
    unmount()

    renderWithQuery(<ClaimStageModal claimId={1} event={stageEvent()} onClose={vi.fn()} />)
    expect(screen.queryByLabelText(/^Etapa/)).not.toBeInTheDocument()
    expect(screen.queryByLabelText(/Inicio/)).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Guardar' })).toBeInTheDocument()
  })
})

describe('ClaimStageCard', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
  })

  it('shows the open stage, the overdue follow-up and the suggestion with the actions allowed', async () => {
    permissions = ['claim-stages.index', 'claim-stages.store', 'claim-stages.update']
    vi.spyOn(claimStagesApi, 'list').mockResolvedValue(stages())
    renderWithQuery(<ClaimStageCard claim={claim} />)

    expect(await screen.findByText(/atrasado/)).toBeInTheDocument()
    expect(screen.getByText('Presupuesto')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Cambiar etapa' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Editar' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Cerrar etapa' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Registrar la sugerida' })).toBeInTheDocument()
  })

  it('is read-only for the cashier and with the claim closed', async () => {
    permissions = ['claim-stages.index']
    vi.spyOn(claimStagesApi, 'list').mockResolvedValue(stages())
    const { unmount } = renderWithQuery(<ClaimStageCard claim={claim} />)
    expect(await screen.findByText(/atrasado/)).toBeInTheDocument()
    expect(screen.queryByRole('button')).not.toBeInTheDocument()
    unmount()

    permissions = ['claim-stages.index', 'claim-stages.store', 'claim-stages.update']
    vi.spyOn(claimStagesApi, 'list').mockResolvedValue(stages({ current: null, suggested_stage: null, stage_mismatch: false, events: [] }))
    renderWithQuery(<ClaimStageCard claim={{ ...claim, status: { value: 'closed', label: 'Cerrado' } }} />)
    expect(await screen.findByText(/no tiene etapa abierta/)).toBeInTheDocument()
    expect(screen.queryByRole('button')).not.toBeInTheDocument()
  })
})
