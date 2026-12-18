import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it } from 'vitest'
import { TimelineBody } from '@/features/claims/ClaimTimelineCard'
import type { ClaimTimeline, ClaimTimelineEvent } from '@/features/claims/timeline'

function event(overrides: Partial<ClaimTimelineEvent>): ClaimTimelineEvent {
  return {
    key: 'x',
    category: { value: 'claim', label: 'Siniestro' },
    type: 'claim_created',
    title: 'Siniestro SIN-000001 registrado',
    description: null,
    reason: null,
    occurred_on: '2026-12-10',
    occurred_at: '2026-12-10T15:00:00.000000Z',
    user_name: 'Recepción Uno',
    automatic: false,
    amount: null,
    amount_includes_tax: null,
    voided: false,
    voided_label: null,
    link: null,
    ...overrides,
  }
}

const timeline: ClaimTimeline = {
  categories: [
    { value: 'claim', label: 'Siniestro' },
    { value: 'invoice', label: 'Facturación' },
    { value: 'authorization', label: 'Autorizaciones' },
  ],
  events: [
    event({
      key: 'invoice-1-cancelled',
      category: { value: 'invoice', label: 'Facturación' },
      type: 'invoice_cancelled',
      title: 'Factura 001-001-0000001 anulada',
      reason: 'Duplicado · Emitida dos veces',
      link: { kind: 'invoice', id: 1 },
    }),
    event({
      key: 'invoice-1-issued',
      category: { value: 'invoice', label: 'Facturación' },
      type: 'invoice_issued',
      title: 'Factura 001-001-0000001 emitida',
      amount: '1980000.00',
      amount_includes_tax: true,
      voided: true,
      voided_label: 'Anulada',
      link: { kind: 'invoice', id: 1 },
    }),
    event({
      key: 'authorization-1-decided',
      category: { value: 'authorization', label: 'Autorizaciones' },
      type: 'authorization_registered',
      title: 'Autorización del presupuesto BUD-000001',
      occurred_at: null,
      amount: '1800000.00',
      amount_includes_tax: false,
    }),
    event({ key: 'delivery-1-delivered', type: 'claim_closed', title: 'Siniestro cerrado', automatic: true, user_name: 'Cajera' }),
  ],
}

function renderBody(data: ClaimTimeline = timeline) {
  render(
    <MemoryRouter>
      <TimelineBody timeline={data} />
    </MemoryRouter>,
  )
}

describe('TimelineBody', () => {
  it('muestra los eventos en el orden de la API, con el IVA rotulado, anulados marcados y enlaces', () => {
    renderBody()

    const titles = screen.getAllByRole('heading', { level: 4 }).map((heading) => heading.textContent)
    expect(titles).toEqual([
      'Factura 001-001-0000001 anulada',
      'Factura 001-001-0000001 emitidaAnulada',
      'Autorización del presupuesto BUD-000001',
      'Siniestro cerrado',
    ])
    expect(screen.getByText('con IVA')).toBeInTheDocument()
    expect(screen.getByText('sin IVA')).toBeInTheDocument()
    expect(screen.getByText('Motivo: Duplicado · Emitida dos veces')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Factura 001-001-0000001 emitida' })).toHaveAttribute('href', '/invoices/1')
    // Sin enlace: la API lo manda en null cuando falta el permiso.
    expect(screen.queryByRole('link', { name: 'Autorización del presupuesto BUD-000001' })).not.toBeInTheDocument()
    // Los cierres automáticos no muestran un usuario.
    expect(screen.getByText('Automático')).toBeInTheDocument()
    expect(screen.queryByText('Cajera')).not.toBeInTheDocument()
  })

  it('filtra por categoría y avisa cuando no queda nada', () => {
    renderBody()

    fireEvent.click(screen.getByRole('button', { name: 'Facturación' }))
    expect(screen.queryByText('Factura 001-001-0000001 anulada')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Facturación' })).toHaveAttribute('aria-pressed', 'false')

    fireEvent.click(screen.getByRole('button', { name: 'Siniestro' }))
    fireEvent.click(screen.getByRole('button', { name: 'Autorizaciones' }))
    expect(screen.getByText('Sin eventos')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Facturación' }))
    expect(screen.getByText('Factura 001-001-0000001 anulada')).toBeInTheDocument()
  })

  it('sin eventos muestra el estado vacío', () => {
    renderBody({ categories: [{ value: 'claim', label: 'Siniestro' }], events: [] })

    expect(screen.getByText('Sin eventos')).toBeInTheDocument()
    expect(screen.queryByRole('group')).not.toBeInTheDocument()
  })
})
