import { useState, type ReactNode } from 'react'
import { Modal } from '@/components/ui/Modal'
import { SelectField, TextareaField } from '@/components/ui/FormField'
import { cancellationReasonCodeLabels, type CancellationReasonCode } from '@/lib/cancellation'
import { validationErrors } from '@/services/api'

interface ConfirmDialogProps {
  open: boolean
  title: string
  message: ReactNode
  confirmLabel?: string
  variant?: 'primary' | 'danger' | 'warning'
  /** Pide un motivo obligatorio (anulaciones y cancelaciones). */
  reason?: {
    label?: string
    /** Nombre del campo en la API, para mostrar su error 422. */
    field?: string
    /** Ofrece además el motivo tipificado, opcional (SEG-03): `reason_code` en la API. */
    withCode?: boolean
  }
  isLoading?: boolean
  /** Campos extra entre el mensaje y el motivo (p. ej. la caja de una anulación, COB-03). */
  children?: ReactNode
  /** Error de la mutación, para mostrar el 422 del motivo. */
  error?: unknown
  onConfirm: (reason?: string, reasonCode?: CancellationReasonCode | null) => void
  onClose: () => void
}

export function ConfirmDialog(props: ConfirmDialogProps) {
  // Se monta de nuevo en cada apertura, así el motivo empieza vacío.
  if (!props.open) return null
  return <ConfirmDialogContent {...props} />
}

function ConfirmDialogContent({
  title,
  message,
  confirmLabel = 'Confirmar',
  variant = 'primary',
  reason,
  children,
  isLoading,
  error,
  onConfirm,
  onClose,
}: ConfirmDialogProps) {
  const [reasonText, setReasonText] = useState('')
  const [reasonCode, setReasonCode] = useState<CancellationReasonCode | ''>('')
  const reasonField = reason?.field ?? 'reason'
  const canConfirm = !isLoading && (!reason || reasonText.trim() !== '')

  return (
    <Modal
      open
      title={title}
      onClose={onClose}
      size="sm"
      busy={isLoading}
      footer={
        <>
          <button type="button" className="btn btn-link link-secondary me-auto" onClick={onClose} disabled={isLoading}>
            Volver
          </button>
          <button
            type="button"
            className={`btn btn-${variant}`}
            disabled={!canConfirm}
            onClick={() =>
              reason?.withCode
                ? onConfirm(reasonText.trim(), reasonCode || null)
                : onConfirm(reason ? reasonText.trim() : undefined)
            }
          >
            {isLoading && <span className="spinner-border spinner-border-sm me-2" aria-hidden="true" />}
            {confirmLabel}
          </button>
        </>
      }
    >
      <div className="mb-3">{message}</div>
      {children}
      {reason?.withCode && (
        <SelectField
          label="Tipo de motivo"
          name="reason_code"
          errors={validationErrors(error)}
          hint="Opcional."
          value={reasonCode}
          onChange={(event) => setReasonCode(event.target.value as CancellationReasonCode | '')}
        >
          <option value="">Sin tipificar</option>
          {Object.entries(cancellationReasonCodeLabels).map(([value, label]) => (
            <option key={value} value={value}>
              {label}
            </option>
          ))}
        </SelectField>
      )}
      {reason && (
        <TextareaField
          label={reason.label ?? 'Motivo'}
          name={reasonField}
          errors={validationErrors(error)}
          required
          rows={3}
          value={reasonText}
          onChange={(event) => setReasonText(event.target.value)}
        />
      )}
    </Modal>
  )
}
