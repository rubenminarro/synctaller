import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'

function renderDialog(onConfirm = vi.fn(), withCode = true) {
  render(
    <ConfirmDialog
      open
      title="Anular pago"
      message="¿Anular el pago?"
      confirmLabel="Anular"
      reason={{ label: 'Motivo de la anulación', withCode }}
      onConfirm={onConfirm}
      onClose={vi.fn()}
    />,
  )
  return onConfirm
}

describe('ConfirmDialog con motivo tipificado (SEG-03)', () => {
  it('envía el motivo y el tipo elegido', () => {
    const onConfirm = renderDialog()

    fireEvent.change(screen.getByLabelText('Tipo de motivo'), { target: { value: 'duplicate' } })
    fireEvent.change(screen.getByLabelText(/Motivo de la anulación/), { target: { value: '  Cargado dos veces  ' } })
    fireEvent.click(screen.getByRole('button', { name: 'Anular' }))

    expect(onConfirm).toHaveBeenCalledWith('Cargado dos veces', 'duplicate')
  })

  it('el tipo es opcional y el texto sigue siendo obligatorio', () => {
    const onConfirm = renderDialog()
    const confirm = screen.getByRole('button', { name: 'Anular' })

    expect(confirm).toBeDisabled()
    fireEvent.change(screen.getByLabelText(/Motivo de la anulación/), { target: { value: 'Error' } })
    fireEvent.click(confirm)

    expect(onConfirm).toHaveBeenCalledWith('Error', null)
  })

  it('sin withCode no muestra el tipo', () => {
    renderDialog(vi.fn(), false)

    expect(screen.queryByLabelText('Tipo de motivo')).not.toBeInTheDocument()
  })
})
