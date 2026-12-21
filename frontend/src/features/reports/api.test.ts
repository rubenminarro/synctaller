import { describe, expect, it } from 'vitest'
import { isUndated, reportParams, reportPath, type ReportFilters } from '@/features/reports/api'

const empty: ReportFilters = {
  date_from: '',
  date_to: '',
  group_by: 'day',
  recipient_type: '',
  client_id: null,
  insurer_id: '',
  status: '',
  settlement_view: 'pending',
  bank_account_id: '',
  card_processor_id: '',
  method: '',
  sign: '',
}

const all: ReportFilters = {
  date_from: '2026-10-01',
  date_to: '2026-10-30',
  group_by: 'month',
  recipient_type: 'insurer',
  client_id: 7,
  insurer_id: '3',
  status: 'open',
  settlement_view: 'pending',
  bank_account_id: '',
  card_processor_id: '',
  method: '',
  sign: '',
}

describe('reportParams', () => {
  it('sin filtros no manda nada (el backend toma el mes en curso), salvo el agrupado de ventas', () => {
    expect(reportParams('clients', empty)).toEqual({})
    expect(reportParams('sales', empty)).toEqual({ group_by: 'day' })
  })

  it('cuentas por cobrar es a hoy: sin fechas, con destinatario y cliente', () => {
    expect(reportParams('receivables', all)).toEqual({ recipient_type: 'insurer', client_id: 7 })
  })

  it('siniestros: período, aseguradora y estado; cada reporte ignora los filtros de otro', () => {
    expect(reportParams('claims', all)).toEqual({ date_from: '2026-10-01', date_to: '2026-10-30', insurer_id: 3, status: 'open' })
    expect(reportParams('budgets', all)).toEqual({ date_from: '2026-10-01', date_to: '2026-10-30' })
  })
})

describe('reportParams de los documentos sin copia del emisor (FAC-01)', () => {
  it('no tiene período ni filtros', () => {
    expect(reportParams('issuer-snapshots', all)).toEqual({})
  })
})

describe('reportParams de las acreditaciones (CON-05)', () => {
  const settlements: ReportFilters = {
    ...all,
    bank_account_id: '3',
    card_processor_id: '5',
    method: 'check',
    sign: 'negative',
  }

  it('pendientes: a hoy, con cuenta y medio', () => {
    expect(reportParams('settlements', { ...settlements, settlement_view: 'pending' })).toEqual({ bank_account_id: 3, method: 'check' })
    expect(isUndated('settlements', { settlement_view: 'pending' })).toBe(true)
    expect(reportPath('settlements', { settlement_view: 'pending' })).toBe('settlements/pending')
  })

  it('comisiones y diferencias: período, cuenta y su filtro propio', () => {
    expect(reportParams('settlements', { ...settlements, settlement_view: 'fees' })).toEqual({
      date_from: '2026-10-01',
      date_to: '2026-10-30',
      bank_account_id: 3,
      card_processor_id: 5,
    })
    expect(reportParams('settlements', { ...settlements, settlement_view: 'differences' })).toEqual({
      date_from: '2026-10-01',
      date_to: '2026-10-30',
      bank_account_id: 3,
      sign: 'negative',
    })
    expect(reportPath('sales', settlements)).toBe('sales')
  })

  it('los otros reportes ignoran los filtros de las acreditaciones', () => {
    expect(reportParams('budgets', settlements)).toEqual({ date_from: '2026-10-01', date_to: '2026-10-30' })
  })
})
