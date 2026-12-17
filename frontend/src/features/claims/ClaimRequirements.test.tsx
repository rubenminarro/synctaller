import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { claimsApi, type Claim } from '@/features/claims/api'
import { ClaimRequirementsCard } from '@/features/claims/ClaimRequirementsCard'
import { claimRequirementsApi, requirementMarkInput, type ClaimRequirementRow, type ClaimRequirements } from '@/features/claims/requirements'
import { requirementInput } from '@/features/insurers/api'

let permissions: string[] = []
vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: (permission: string) => permissions.includes(permission) }) }))

function renderWithQuery(ui: React.ReactElement) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  return render(<QueryClientProvider client={queryClient}>{ui}</QueryClientProvider>)
}

const claim = (status: 'open' | 'closed' | 'cancelled' = 'open') => ({ id: 1, code: 'SIN-000001', status: { value: status, label: status } }) as Claim

function row(overrides: Partial<ClaimRequirementRow> = {}): ClaimRequirementRow {
  return {
    requirement: { id: 7, name: 'Denuncia policial', description: 'Original y copia.', stage: { value: 'inspection', label: 'Inspección del perito' }, is_active: true },
    status: { value: 'pending', label: 'Pendiente' },
    notes: null,
    document: null,
    checked_by: null,
    checked_at: null,
    ...overrides,
  }
}

function checklist(rows: ClaimRequirementRow[]): ClaimRequirements {
  return { claim_status: { value: 'open', label: 'Abierto' }, pending_count: rows.filter((r) => r.status.value === 'pending').length, requirements: rows }
}

describe('ClaimRequirementsCard', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.spyOn(claimsApi, 'documents').mockResolvedValue([])
  })

  it('muestra la lista con su marca y, sin claims.update, solo consulta', async () => {
    permissions = ['insurer-requirements.index']
    vi.spyOn(claimRequirementsApi, 'list').mockResolvedValue(
      checklist([row(), row({ requirement: { ...row().requirement, id: 8, name: 'Fotos' }, status: { value: 'done', label: 'Cumplido' }, checked_by: { id: 1, name: 'Ana' }, checked_at: '2026-12-17T10:00:00-03:00' })]),
    )

    renderWithQuery(<ClaimRequirementsCard claim={claim()} />)

    expect(await screen.findByText('Denuncia policial')).toBeInTheDocument()
    expect(screen.getByText('1 pendiente')).toBeInTheDocument()
    expect(screen.getByText(/Ana/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Cumplido' })).not.toBeInTheDocument()
  })

  it('con claims.update marca un requisito con notas y vuelve a pendiente otro; cancelado, sin botones', async () => {
    permissions = ['insurer-requirements.index', 'claims.update']
    const user = userEvent.setup()
    vi.spyOn(claimRequirementsApi, 'list').mockResolvedValue(
      checklist([row(), row({ requirement: { ...row().requirement, id: 8, name: 'Fotos' }, status: { value: 'not_applicable', label: 'No corresponde' } })]),
    )
    const mark = vi.spyOn(claimRequirementsApi, 'mark').mockResolvedValue(row())

    const { unmount } = renderWithQuery(<ClaimRequirementsCard claim={claim('closed')} />)

    await user.click((await screen.findAllByRole('button', { name: 'Cumplido' }))[0])
    await user.type(screen.getByLabelText('Notas'), 'Entregada al perito.')
    await user.click(screen.getByRole('button', { name: 'Guardar' }))
    expect(mark).toHaveBeenCalledWith(1, 7, { status: 'done', notes: 'Entregada al perito.', claim_document_id: null })

    await user.click(screen.getByRole('button', { name: 'Pendiente' }))
    expect(mark).toHaveBeenCalledWith(1, 8, { status: 'pending', notes: null, claim_document_id: null })
    unmount()

    renderWithQuery(<ClaimRequirementsCard claim={claim('cancelled')} />)
    expect(await screen.findByText('Denuncia policial')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Cumplido' })).not.toBeInTheDocument()
  })
})

describe('cuerpos de los requisitos', () => {
  it('la marca manda el documento como número y las notas vacías en null', () => {
    expect(requirementMarkInput({ status: 'done', notes: '  ', claim_document_id: '12' })).toEqual({ status: 'done', notes: null, claim_document_id: 12 })
  })

  it('el requisito recorta el nombre y manda la etapa vacía en null', () => {
    expect(requirementInput({ name: ' Denuncia ', description: '', stage: '', is_active: true })).toEqual({
      name: 'Denuncia',
      description: null,
      stage: null,
      is_active: true,
    })
  })
})
