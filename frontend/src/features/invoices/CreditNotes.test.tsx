import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { creditNotesApi, type CreditNote, type CreditNoteDocument, type Invoice } from '@/features/invoices/api'
import { CreditNoteDocuments, CreditNoteFormModal, CreditNotesCard } from '@/features/invoices/CreditNotes'

// Permisos del usuario de cada caso.
let permissions: string[] = []
vi.mock('@/features/auth/useAuth', () => ({ useAuth: () => ({ can: (permission: string) => permissions.includes(permission), user: { id: 1 } }) }))

const pdf: CreditNoteDocument = {
  id: 3,
  credit_note_id: 5,
  original_name: 'nota.pdf',
  mime: 'application/pdf',
  size: 2048,
  sha256: 'abc',
  notes: null,
  uploaded_by: { id: 2, name: 'Caja Uno' },
  created_at: '2026-12-15T10:00:00Z',
}

function note(overrides: Partial<CreditNote> = {}): CreditNote {
  return {
    id: 5,
    invoice_id: 7,
    number: '001-001-0000045',
    stamp_number: '12345678',
    issue_date: '2026-12-15',
    reason: 'Acordado con el cliente.',
    reason_code: { value: 'discount', label: 'Descuento o bonificación' },
    issuer_snapshot_available: true,
    issuer: null,
    status: { value: 'registered', label: 'Registrada' },
    total: '1000',
    items: [],
    registered_by: { id: 2, name: 'Caja Uno' },
    verified_at: null,
    verified_by: null,
    documents: [],
    cancelled_at: null,
    cancelled_by: null,
    cancellation_reason: null,
    cancellation_reason_code: null,
    pending_approval: null,
    created_at: '2026-12-15T10:00:00Z',
    ...overrides,
  }
}

function invoice(notes: CreditNote[]): Invoice {
  return {
    id: 7,
    number: '001-001-0000007',
    status: { value: 'issued', label: 'Emitida' },
    kind: { value: 'standard', label: 'Factura' },
    work_order_id: 1,
    client_id: 1,
    stamp: { id: 1, stamp_number: '12345678', valid_from: null, valid_until: null },
    issuer_snapshot_available: true,
    issuer: null,
    customer: { name: 'Cliente', tax_id: '80012345-6', address: null, phone: null, email: null, missing: [] },
    condition: { value: 'credit', label: 'Crédito' },
    issue_date: '2026-12-15',
    due_date: null,
    is_cancellable: false,
    totals: { exempt: '0', taxed_5: '0', taxed_10: '11000', iva_5: '0', iva_10: '1000', iva_total: '1000', discount: '0', total: '11000' },
    payment_summary: {
      paid_total: '0.00',
      credited_total: '1000.00',
      withheld_total: '0.00',
      balance: '10000.00',
      status: 'partial',
      vat_withholding_suggestion: null,
    },
    items: [
      {
        id: 11,
        source: { type: 'work_order_item', id: 1 },
        description: 'Tornillos',
        quantity: '1.00',
        tax_rate: { value: 10, label: 'IVA 10%' },
        advance_invoice: null,
        base_unit_price: '10000',
        unit_price: '11000',
        gross_amount: '11000',
        discount: '0',
        total: '11000',
      },
    ],
    credit_notes: notes,
    issued_at: null,
    issued_by: null,
    cancelled_at: null,
    cancelled_by: null,
    cancellation_reason: null,
    cancellation_reason_code: null,
    created_by: 1,
    created_at: '2026-12-15T10:00:00Z',
    updated_at: '2026-12-15T10:00:00Z',
  }
}

function renderWithQuery(element: React.ReactElement) {
  const queryClient = new QueryClient({ defaultOptions: { mutations: { retry: false } } })
  return render(<QueryClientProvider client={queryClient}>{element}</QueryClientProvider>)
}

describe('notas de crédito: motivo, verificación y adjuntos (FAC-03)', () => {
  beforeEach(() => {
    permissions = []
    vi.restoreAllMocks()
  })

  it('el registro manda el tipo de motivo elegido', async () => {
    const user = userEvent.setup()
    const create = vi.spyOn(creditNotesApi, 'create').mockResolvedValue(note())
    renderWithQuery(<CreditNoteFormModal invoice={invoice([])} onClose={() => {}} />)

    await user.type(screen.getByLabelText(/^Número/), '001-001-0000045')
    await user.type(screen.getByLabelText(/^Timbrado/), '12345678')
    await user.selectOptions(screen.getByLabelText(/^Tipo de motivo/), 'price_error')
    await user.type(screen.getByLabelText(/^Motivo/), 'Precio mal cargado.')
    await user.type(screen.getByLabelText('Importe a acreditar: Tornillos'), '1000')
    await user.click(screen.getByRole('button', { name: 'Registrar' }))

    expect(create).toHaveBeenCalledWith(7, expect.objectContaining({ reason_code: 'price_error', reason: 'Precio mal cargado.' }))
  })

  it('el administrador verifica solo con un adjunto', async () => {
    permissions = ['invoice-credit-notes.verify']
    const user = userEvent.setup()
    const verify = vi.spyOn(creditNotesApi, 'verify').mockResolvedValue(note())

    const { unmount } = renderWithQuery(<CreditNotesCard invoice={invoice([note()])} />)
    expect(screen.getByText('Sin verificar')).toBeInTheDocument()
    expect(screen.getByText('Descuento o bonificación:')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Verificar/ })).toBeDisabled()
    unmount()

    renderWithQuery(<CreditNotesCard invoice={invoice([note({ documents: [pdf] })])} />)
    await user.click(screen.getByRole('button', { name: /Verificar/ }))
    await user.click(screen.getAllByRole('button', { name: 'Verificar' }).at(-1) as HTMLElement)
    expect(verify).toHaveBeenCalledWith(7, 5)
  })

  it('el cajero adjunta y descarga, pero no verifica ni da de baja', () => {
    permissions = ['credit-note-documents.store', 'credit-note-documents.download']
    renderWithQuery(<CreditNotesCard invoice={invoice([note({ documents: [pdf] })])} />)

    expect(screen.getByRole('button', { name: /Adjuntar documento/ })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Descargar nota.pdf' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Dar de baja nota.pdf' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Verificar/ })).not.toBeInTheDocument()
  })

  it('una nota verificada no admite adjuntos nuevos ni bajas', () => {
    permissions = ['credit-note-documents.store', 'credit-note-documents.download', 'credit-note-documents.destroy', 'invoice-credit-notes.verify']
    const verified = note({ documents: [pdf], verified_at: '2026-12-15T12:00:00Z', verified_by: { id: 1, name: 'Admin' } })
    renderWithQuery(<CreditNoteDocuments invoice={invoice([verified])} note={verified} />)

    expect(screen.getByRole('button', { name: 'Descargar nota.pdf' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Adjuntar documento/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Dar de baja nota.pdf' })).not.toBeInTheDocument()
  })

  it('el adjunto se sube con sus notas', async () => {
    permissions = ['credit-note-documents.store']
    const user = userEvent.setup()
    const upload = vi.spyOn(creditNotesApi, 'uploadDocument').mockResolvedValue(pdf)
    renderWithQuery(<CreditNoteDocuments invoice={invoice([note()])} note={note()} />)

    await user.click(screen.getByRole('button', { name: /Adjuntar documento/ }))
    const file = new File(['<?xml version="1.0"?><rDE/>'], 'nota.xml', { type: 'text/xml' })
    await user.upload(screen.getByLabelText('Archivo'), file)
    await user.type(screen.getByLabelText('Notas'), 'XML del documento')
    await user.click(screen.getByRole('button', { name: 'Subir' }))

    expect(upload).toHaveBeenCalledWith(7, 5, file, 'XML del documento')
  })
})
