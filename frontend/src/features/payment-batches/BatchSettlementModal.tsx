import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { SelectField, TextareaField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { bankAccountsApi } from '@/features/bank-accounts/api'
import { BATCH_INVALIDATE, paymentBatchesApi, type PaymentBatch } from '@/features/payment-batches/api'
import { settlementConfirmInput } from '@/features/payment-settlements/settlementInput'
import { formatDate, formatGuarani, todayInput } from '@/lib/format'
import { toInput, toNumber } from '@/lib/forms'
import { toast } from '@/lib/toast'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

/**
 * Acreditar un lote de pago (CON-03, regla 11): la transferencia es un solo movimiento del banco. El formulario es el de
 * la transferencia (CON-02a), con el importe del lote; la diferencia la calcula el backend.
 */
export function BatchSettlementModal({ batch, onClose }: { batch: PaymentBatch; onClose: () => void }) {
  const [bankAccountId, setBankAccountId] = useState('')
  const [creditedOn, setCreditedOn] = useState(todayInput())
  const [creditedAmount, setCreditedAmount] = useState(toInput(Math.round(Number(batch.transfer_amount))))
  const [bankCharges, setBankCharges] = useState('')
  const [differenceReason, setDifferenceReason] = useState('')
  const [notes, setNotes] = useState('')

  const accounts = useQuery({
    queryKey: ['bank-accounts', { is_active: 1, per_page: 100 }],
    queryFn: () => bankAccountsApi.list({ is_active: 1, per_page: 100 }),
  })

  const mutation = useApiMutation(
    () =>
      paymentBatchesApi.confirmSettlement(
        batch.id,
        settlementConfirmInput({ bankAccountId, creditedOn, creditedAmount, bankCharges, differenceReason, notes }),
      ),
    {
      invalidate: BATCH_INVALIDATE,
      onSuccess: (outcome) => {
        toast.success(
          outcome.pending
            ? 'La acreditación del lote con diferencia quedó pendiente de aprobación: la debe aprobar otro usuario.'
            : 'Acreditación del lote registrada: sus cobros quedaron acreditados.',
        )
        onClose()
      },
    },
  )
  const errors = validationErrors(mutation.error)

  // Solo como referencia: la diferencia que se guarda la calcula el backend.
  const credited = toNumber(creditedAmount)
  const difference = credited === null ? null : credited + (toNumber(bankCharges) ?? 0) - Math.round(Number(batch.transfer_amount))

  return (
    <FormModal
      title={`Acreditar el lote ${batch.code}`}
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
      submitLabel="Confirmar"
      size="lg"
    >
      <p className="text-secondary">
        {batch.method.label} de <strong>{formatGuarani(batch.transfer_amount)}</strong> del {formatDate(batch.batch_date)} ·{' '}
        {batch.client?.display_name} · {batch.invoices_count} facturas · {batch.reference}. Acreditar no cambia los cobros ni
        el saldo de las facturas.
      </p>
      <div className="row">
        <div className="col-md-6">
          <SelectField
            label="Cuenta del taller"
            name="bank_account_id"
            required
            autoFocus
            value={bankAccountId}
            onChange={(event) => setBankAccountId(event.target.value)}
            errors={errors}
            hint={accounts.data?.items.length === 0 ? 'No hay cuentas activas: el administrador las carga en Cuentas bancarias.' : undefined}
          >
            <option value="">Elegir…</option>
            {accounts.data?.items.map((account) => (
              <option key={account.id} value={account.id}>
                {account.name} ({account.bank_name}, {account.account_number})
              </option>
            ))}
          </SelectField>
        </div>
        <div className="col-md-6">
          <TextField
            label="Fecha de acreditación"
            name="credited_on"
            required
            type="date"
            min={batch.batch_date}
            max={todayInput()}
            value={creditedOn}
            onChange={(event) => setCreditedOn(event.target.value)}
            errors={errors}
            hint={`No antes del lote (${formatDate(batch.batch_date)}).`}
          />
        </div>
        <div className="col-md-6">
          <TextField
            label="Importe acreditado (Gs.)"
            name="credited_amount"
            required
            type="number"
            inputMode="numeric"
            min={1}
            step={1}
            value={creditedAmount}
            onChange={(event) => setCreditedAmount(event.target.value)}
            errors={errors}
            hint="Lo que figura en el extracto."
          />
        </div>
        <div className="col-md-6">
          <TextField
            label="Gastos bancarios (Gs.)"
            name="bank_charges"
            type="number"
            inputMode="numeric"
            min={0}
            step={1}
            value={bankCharges}
            onChange={(event) => setBankCharges(event.target.value)}
            errors={errors}
            hint="Lo que descontó el banco. Vacío: sin gastos."
          />
        </div>
      </div>
      <TextareaField
        label="Motivo de la diferencia"
        name="difference_reason"
        rows={2}
        maxLength={1000}
        value={differenceReason}
        onChange={(event) => setDifferenceReason(event.target.value)}
        errors={errors}
        hint={
          difference === null || difference === 0
            ? 'Solo si lo acreditado más los gastos no coincide con la transferencia.'
            : `Diferencia de referencia: ${formatGuarani(difference)}. Es obligatorio y, según la configuración del taller, puede necesitar la aprobación de otro usuario.`
        }
      />
      <TextareaField label="Notas" name="notes" rows={2} maxLength={1000} value={notes} onChange={(event) => setNotes(event.target.value)} errors={errors} />
    </FormModal>
  )
}
