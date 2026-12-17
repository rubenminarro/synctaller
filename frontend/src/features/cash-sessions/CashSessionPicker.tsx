import { useCurrentCashSessions } from '@/features/cash-sessions/useCurrentCashSessions'
import { Link } from 'react-router-dom'
import { SelectField } from '@/components/ui/FormField'
import { useAuth } from '@/features/auth/useAuth'
import type { ValidationErrors } from '@/types/api'

interface CashSessionPickerProps {
  /** ¿La operación es en efectivo? Solo el efectivo puede exigir una caja abierta (D-07a). */
  cash: boolean
  value: number | null
  onChange: (value: number | null) => void
  errors?: ValidationErrors
  /** En una anulación, la caja solo se usa si la del pago ya cerró (regla 14). */
  forCancellation?: boolean
}

/**
 * Caja de un cobro, un pago a proveedor o su anulación (COB-03, regla 10). Con una sola caja abierta la muestra y la
 * API la toma sola; con varias, pide elegir; sin ninguna, avisa si el taller exige caja para el efectivo. Que esté
 * abierta y autorizada lo vuelve a comprobar la API.
 */
export function CashSessionPicker({ cash, value, onChange, errors, forCancellation = false }: CashSessionPickerProps) {
  const { can } = useAuth()
  const query = useCurrentCashSessions()

  if (!query.data) return null

  const { sessions, sessionRequired } = query.data
  const hint = forCancellation ? 'Se usa solo si la caja del pago ya cerró.' : undefined

  if (sessions.length === 0) {
    if (!cash || !sessionRequired) return null

    return (
      <div className="alert alert-warning py-2" role="alert">
        El taller exige una caja abierta para operar en efectivo y no tiene ninguna.
        {can('cash-sessions.index') && (
          <>
            {' '}
            Ábrala en <Link to="/cash-sessions">Caja</Link>.
          </>
        )}
      </div>
    )
  }

  if (sessions.length === 1) {
    return (
      <p className="small text-secondary">
        {forCancellation ? 'Caja de la anulación, si la del pago ya cerró' : 'Caja'}: <strong>{sessions[0].cash_register?.name}</strong>
      </p>
    )
  }

  return (
    <SelectField
      label={forCancellation ? 'Caja de la anulación' : 'Caja'}
      name="cash_session_id"
      required={!forCancellation}
      hint={hint}
      value={value ?? ''}
      onChange={(event) => onChange(event.target.value === '' ? null : Number(event.target.value))}
      errors={errors}
    >
      <option value="">Elegir caja…</option>
      {sessions.map((session) => (
        <option key={session.id} value={session.id}>
          {session.cash_register?.name}
        </option>
      ))}
    </SelectField>
  )
}
