import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { SelectField, TextareaField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { useAuth } from '@/features/auth/useAuth'
import { cashRegistersApi } from '@/features/cash-registers/api'
import { CASH_MOVEMENT_TYPES, cashSessionsApi, type CashMovementType, type CashSession } from '@/features/cash-sessions/api'
import { formatGuarani } from '@/lib/format'
import { nullIfEmpty, toInput, toNumber } from '@/lib/forms'
import { toast } from '@/lib/toast'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

/**
 * Apertura (COB-02): una caja activa, sin sesión sin cerrar, en la que el usuario está autorizado, y el fondo inicial.
 * La lista es solo ayuda: la API vuelve a comprobar todo.
 */
export function OpenCashSessionModal({ onClose }: { onClose: () => void }) {
  const { user, can } = useAuth()
  const registers = useQuery({ queryKey: ['cash-registers'], queryFn: cashRegistersApi.list, enabled: can('cash-registers.index') })
  const available = (registers.data ?? []).filter(
    (register) => register.is_active && register.current_session === null && register.users.some((authorized) => authorized.id === user?.id),
  )
  const [registerId, setRegisterId] = useState<number | null>(null)
  // P-3: el fondo es libre; se sugiere lo contado en el último cierre de esa caja mientras no se escriba otro.
  const [opening, setOpening] = useState<string | null>(null)
  const selected = registerId ?? (available.length === 1 ? available[0].id : null)
  const lastClosed = useQuery({
    queryKey: ['cash-sessions', 'list', { cash_register_id: selected, status: 'closed', per_page: 1 }],
    queryFn: () => cashSessionsApi.list({ cash_register_id: selected, status: 'closed', per_page: 1 }),
    enabled: selected !== null,
  })
  const lastCounted = lastClosed.data?.items[0]?.counted_cash ?? null
  const openingValue = opening ?? (lastCounted !== null ? toInput(Math.round(Number(lastCounted))) : '0')

  const mutation = useApiMutation(() => cashSessionsApi.open({ cash_register_id: selected ?? 0, opening_amount: toNumber(openingValue) }), {
    invalidate: [['cash-sessions'], ['cash-registers']],
    successMessage: 'Caja abierta.',
    onSuccess: onClose,
  })
  const errors = validationErrors(mutation.error)

  return (
    <FormModal title="Abrir caja" onClose={onClose} onSubmit={() => mutation.mutate()} isSubmitting={mutation.isPending} submitLabel="Abrir caja">
      {registers.isLoading && <LoadingState label="Cargando cajas…" />}
      {registers.error && <ErrorState error={registers.error} onRetry={() => void registers.refetch()} />}
      {registers.data && available.length === 0 && (
        <div className="alert alert-warning">No hay cajas para abrir: tienen que estar activas, cerradas y tenerlo entre sus usuarios autorizados.</div>
      )}
      {available.length > 0 && (
        <SelectField
          label="Caja"
          name="cash_register_id"
          required
          value={selected ?? ''}
          onChange={(event) => setRegisterId(event.target.value === '' ? null : Number(event.target.value))}
          errors={errors}
        >
          <option value="">Elegir caja…</option>
          {available.map((register) => (
            <option key={register.id} value={register.id}>
              {register.name}
            </option>
          ))}
        </SelectField>
      )}
      <TextField
        label="Fondo inicial (Gs.)"
        name="opening_amount"
        required
        type="number"
        inputMode="numeric"
        min={0}
        step={1}
        value={openingValue}
        onChange={(event) => setOpening(event.target.value)}
        errors={errors}
        hint={lastCounted !== null ? `El efectivo con que empieza la caja. Sugerido: lo contado en el último cierre (${formatGuarani(lastCounted)}).` : 'El efectivo con que empieza la caja.'}
      />
    </FormModal>
  )
}

/** Ingreso, egreso o retiro de efectivo de una caja abierta (COB-03). No se edita: se anula con motivo. */
export function CashMovementFormModal({ session, onClose }: { session: CashSession; onClose: () => void }) {
  const [type, setType] = useState<CashMovementType>('withdrawal')
  const [amount, setAmount] = useState('')
  const [description, setDescription] = useState('')

  const mutation = useApiMutation(() => cashSessionsApi.createMovement(session.id, { type, amount: toNumber(amount), description: description.trim() }), {
    invalidate: [['cash-sessions']],
    successMessage: 'Movimiento registrado.',
    onSuccess: onClose,
  })
  const errors = validationErrors(mutation.error)

  return (
    <FormModal title={`Movimiento · ${session.cash_register?.name ?? 'caja'}`} onClose={onClose} onSubmit={() => mutation.mutate()} isSubmitting={mutation.isPending} submitLabel="Registrar">
      <div className="row">
        <div className="col-md-6">
          <SelectField label="Tipo" name="type" required value={type} onChange={(event) => setType(event.target.value as CashMovementType)} errors={errors}>
            {Object.entries(CASH_MOVEMENT_TYPES).map(([value, label]) => (
              <option key={value} value={value}>
                {label}
              </option>
            ))}
          </SelectField>
        </div>
        <div className="col-md-6">
          <TextField
            label="Monto (Gs.)"
            name="amount"
            required
            type="number"
            inputMode="numeric"
            min={1}
            step={1}
            autoFocus
            value={amount}
            onChange={(event) => setAmount(event.target.value)}
            errors={errors}
          />
        </div>
      </div>
      <TextField
        label="Descripción"
        name="description"
        required
        minLength={3}
        maxLength={255}
        value={description}
        onChange={(event) => setDescription(event.target.value)}
        errors={errors}
        hint="Por ejemplo, retiro para depósito bancario o compra de insumos."
      />
    </FormModal>
  )
}

/**
 * Cierre con arqueo (COB-04): el efectivo contado. El esperado y la diferencia los calcula la API; la diferencia que
 * se muestra mientras se escribe es solo una referencia. Con diferencia, la justificación es obligatoria y, según la
 * política de SEG-04, el cierre puede quedar pendiente de aprobación.
 */
export function CloseCashSessionModal({ sessionId, onClose }: { sessionId: number; onClose: () => void }) {
  const query = useQuery({ queryKey: ['cash-sessions', 'detail', sessionId], queryFn: () => cashSessionsApi.show(sessionId) })
  const [counted, setCounted] = useState('')
  const [reason, setReason] = useState('')
  const session = query.data

  const mutation = useApiMutation(() => cashSessionsApi.close(sessionId, { counted_cash: toNumber(counted), difference_reason: nullIfEmpty(reason) }), {
    invalidate: [['cash-sessions'], ['cash-registers'], ['operation-approvals']],
    onSuccess: (outcome) => {
      toast.success(outcome.pending ? 'El cierre con diferencia quedó pendiente de aprobación: lo debe aprobar otro usuario.' : 'Caja cerrada.')
      onClose()
    },
  })
  const errors = validationErrors(mutation.error)

  const expected = session?.summary ? Number(session.summary.expected_cash) : null
  const countedValue = toNumber(counted)
  const preview = expected !== null && countedValue !== null ? countedValue - expected : null

  return (
    <FormModal
      title={`Cerrar caja · ${session?.cash_register?.name ?? ''}`}
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
      submitLabel="Cerrar caja"
    >
      {query.error && <ErrorState error={query.error} onRetry={() => void query.refetch()} />}
      {!session && !query.error && <LoadingState />}
      {session?.summary && (
        <>
          <p>
            Efectivo esperado: <strong>{formatGuarani(session.summary.expected_cash)}</strong>
            <span className="small text-secondary d-block">Fondo inicial, más los cobros y menos los pagos en efectivo, más los movimientos.</span>
          </p>
          <TextField
            label="Efectivo contado (Gs.)"
            name="counted_cash"
            required
            type="number"
            inputMode="numeric"
            min={0}
            step={1}
            autoFocus
            value={counted}
            onChange={(event) => setCounted(event.target.value)}
            errors={errors}
            hint={
              preview === null
                ? 'Lo que hay en la caja al cerrar.'
                : preview === 0
                  ? 'Sin diferencia.'
                  : `${preview < 0 ? 'Faltante' : 'Sobrante'} de ${formatGuarani(Math.abs(preview))} (lo confirma la API al cerrar).`
            }
          />
          <TextareaField
            label="Justificación de la diferencia"
            name="difference_reason"
            required={preview !== null && preview !== 0}
            rows={3}
            maxLength={1000}
            value={reason}
            onChange={(event) => setReason(event.target.value)}
            errors={errors}
            hint="Obligatoria si hay diferencia. Según la política de autorizaciones, el cierre con diferencia puede necesitar la aprobación de otro usuario."
          />
        </>
      )}
    </FormModal>
  )
}
