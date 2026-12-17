import { describe, expect, it } from 'vitest'
import { authorizationInput, type AuthorizationHeader, type AuthorizationRow } from '@/features/insurer-authorizations/api'

const header: AuthorizationHeader = {
  amounts_include_tax: null,
  decided_at: '2026-10-30',
  valid_until: '',
  channel: 'email',
  authorization_number: ' AUT-001 ',
  adjuster_name: '',
  notes: '',
  document_ids: [],
}

const rows: AuthorizationRow[] = [
  { budget_item_id: 1, decision: 'partial', authorized_total: ' 330000 ', authorized_quantity: '', rejection_reason: 'price_adjusted', notes: 'Tope del baremo.' },
  { budget_item_id: 2, decision: 'authorized', authorized_total: '999', authorized_quantity: '9', rejection_reason: 'other', notes: '' },
  { budget_item_id: 3, decision: 'not_covered', authorized_total: '', authorized_quantity: '', rejection_reason: '', notes: '' },
]

describe('authorizationInput', () => {
  it('manda una línea por ítem; importe y cantidad solo en las parciales; motivo en las parciales y no cubiertas', () => {
    const body = authorizationInput({ ...header, amounts_include_tax: true }, rows)

    expect(body.amounts_include_tax).toBe(true)
    expect(body.authorization_number).toBe('AUT-001')
    expect(body.adjuster_name).toBeNull()
    expect(body.items).toEqual([
      { budget_item_id: 1, decision: 'partial', authorized_total: '330000', authorized_quantity: null, rejection_reason: 'price_adjusted', notes: 'Tope del baremo.' },
      { budget_item_id: 2, decision: 'authorized', notes: null },
      // Sin elegir el motivo va en null: el backend lo exige (SIN-03, regla 9).
      { budget_item_id: 3, decision: 'not_covered', rejection_reason: null, notes: null },
    ])
  })

  it('sin elegir la unidad la manda en null (el backend la exige) y sin documentos no manda document_ids', () => {
    const body = authorizationInput(header, rows)

    expect(body.amounts_include_tax).toBeNull()
    expect(body).not.toHaveProperty('document_ids')
    expect(authorizationInput({ ...header, document_ids: [7] }, rows)).toMatchObject({ document_ids: [7] })
  })

  it('la vigencia vacía va en null (SIN-03)', () => {
    expect(authorizationInput(header, rows).valid_until).toBeNull()
    expect(authorizationInput({ ...header, valid_until: '2026-11-29' }, rows).valid_until).toBe('2026-11-29')
  })
})
