import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { SelectField, TextareaField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { bankAccountsApi } from '@/features/bank-accounts/api'
import { cardProcessorsApi } from '@/features/card-processors/api'
import { cardSettlementsApi, type PendingSettlementPayment } from '@/features/payment-settlements/api'
import {
  cardSettlementInput,
  cardSettlementPreviewInput,
  type CardSettlementForm,
  type CardSettlementLineForm,
} from '@/features/payment-settlements/cardSettlementInput'
import { formatDate, formatGuarani, todayInput } from '@/lib/format'
import { toast } from '@/lib/toast'
import { useApiMutation } from '@/lib/useApiMutation'
import { isApiError, validationErrors } from '@/services/api'

const INVALIDATE = [['payment-settlements'], ['card-settlements'], ['payments'], ['invoices'], ['operation-approvals']]

/** Espera antes de pedir la vista previa, para no llamar a la API en cada tecla. */
const PREVIEW_DELAY_MS = 400

/**
 * Registrar la liquidación de una procesadora (CON-02b): la cabecera de la factura-liquidación y una fila por cobro con
 * su comisión (IVA incluido) y sus retenciones. Los totales, el neto esperado y la diferencia los calcula el backend
 * (vista previa, P-7): el formulario no repite la cuenta. La factura-liquidación se adjunta después, en el detalle.
 */
export function CardSettlementModal({
  payments,
  onClose,
  onRegistered,
}: {
  payments: PendingSettlementPayment[]
  onClose: () => void
  /** Después de registrar: la pantalla limpia la selección de cobros. */
  onRegistered?: () => void
}) {
  const latestPayment = payments.reduce((latest, payment) => (payment.payment_date > latest ? payment.payment_date : latest), '')
  const [form, setForm] = useState<Omit<CardSettlementForm, 'lines'>>({
    processorId: '',
    bankAccountId: '',
    documentNumber: '',
    stampNumber: '',
    documentDate: todayInput(),
    creditedOn: todayInput(),
    commissionVat: '',
    creditedAmount: '',
    differenceReason: '',
    notes: '',
  })
  const [lines, setLines] = useState<CardSettlementLineForm[]>(
    payments.map((payment) => ({ paymentId: payment.id, commission: '', vatWithholding: '', incomeWithholding: '' })),
  )
  const set = (field: keyof typeof form) => (event: { target: { value: string } }) => setForm((current) => ({ ...current, [field]: event.target.value }))
  const setLine = (index: number, field: keyof Omit<CardSettlementLineForm, 'paymentId'>, value: string) =>
    setLines((current) => current.map((line, i) => (i === index ? { ...line, [field]: value } : line)))

  const processors = useQuery({
    queryKey: ['card-processors', { is_active: 1, per_page: 100 }],
    queryFn: () => cardProcessorsApi.list({ is_active: 1, per_page: 100 }),
  })
  const accounts = useQuery({
    queryKey: ['bank-accounts', { is_active: 1, per_page: 100 }],
    queryFn: () => bankAccountsApi.list({ is_active: 1, per_page: 100 }),
  })

  // Vista previa: lo que calcula el backend con los datos cargados, sin guardar.
  const previewBody = JSON.stringify(cardSettlementPreviewInput({ ...form, lines }))
  const [debouncedBody, setDebouncedBody] = useState(previewBody)
  useEffect(() => {
    const timer = setTimeout(() => setDebouncedBody(previewBody), PREVIEW_DELAY_MS)
    return () => clearTimeout(timer)
  }, [previewBody])
  // Se pide cuando cada cobro tiene su comisión (la API la exige, 0 si no hay), mirando el cuerpo que se envía y no
  // el formulario en vivo, que va 400 ms adelante. La clave no empieza con 'card-settlements': al registrar se
  // invalida ese prefijo y la vista previa no debe volver a pedirse.
  const previewReady = lines.every((line) => line.commission.trim() !== '')
  const bodyReady = (JSON.parse(debouncedBody) as ReturnType<typeof cardSettlementPreviewInput>).lines.every(
    (line) => line.commission_amount !== null,
  )
  const preview = useQuery({
    queryKey: ['card-settlement-preview', debouncedBody],
    queryFn: () => cardSettlementsApi.preview(JSON.parse(debouncedBody)),
    enabled: bodyReady,
    retry: false,
  })
  // Sin todas las comisiones no se muestran totales viejos.
  const totals = previewReady ? preview.data : undefined
  const netByPayment = new Map(totals?.lines.map((line) => [line.payment_id, line.net_amount]))

  const mutation = useApiMutation(() => cardSettlementsApi.register(cardSettlementInput({ ...form, lines })), {
    invalidate: INVALIDATE,
    // Con la política de SEG-04, una diferencia puede quedar pendiente de aprobación (202).
    onSuccess: (outcome) => {
      toast.success(
        outcome.pending
          ? 'La liquidación con diferencia quedó pendiente de aprobación: la debe aprobar otro usuario.'
          : 'Liquidación registrada: sus cobros quedaron acreditados.',
      )
      onRegistered?.()
      onClose()
    },
  })
  const errors = validationErrors(mutation.error)
  const previewProblem = !previewReady
    ? 'Cargue la comisión de cada cobro (0 si no hay) para ver los totales.'
    : preview.error && isApiError(preview.error)
      ? preview.error.message
      : null
  const difference = totals?.difference_amount ?? null

  return (
    <FormModal
      title="Registrar liquidación de tarjeta"
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
      submitLabel="Registrar"
      size="xl"
    >
      <div className="row">
        <div className="col-md-4">
          <SelectField
            label="Procesadora"
            name="card_processor_id"
            required
            autoFocus
            value={form.processorId}
            onChange={set('processorId')}
            errors={errors}
            hint={processors.data?.items.length === 0 ? 'No hay procesadoras activas: el administrador las carga en Procesadoras de tarjeta.' : undefined}
          >
            <option value="">Elegir…</option>
            {processors.data?.items.map((processor) => (
              <option key={processor.id} value={processor.id}>
                {processor.name}
              </option>
            ))}
          </SelectField>
        </div>
        <div className="col-md-4">
          <TextField
            label="N.º de factura-liquidación"
            name="document_number"
            required
            maxLength={20}
            value={form.documentNumber}
            onChange={set('documentNumber')}
            errors={errors}
            hint="Por ejemplo, 001-001-0004567."
          />
        </div>
        <div className="col-md-4">
          <TextField label="Timbrado" name="stamp_number" required maxLength={30} value={form.stampNumber} onChange={set('stampNumber')} errors={errors} />
        </div>
        <div className="col-md-4">
          <TextField
            label="Fecha del documento"
            name="document_date"
            required
            type="date"
            max={todayInput()}
            value={form.documentDate}
            onChange={set('documentDate')}
            errors={errors}
          />
        </div>
        <div className="col-md-4">
          <SelectField label="Cuenta del taller" name="bank_account_id" required value={form.bankAccountId} onChange={set('bankAccountId')} errors={errors}>
            <option value="">Elegir…</option>
            {accounts.data?.items.map((account) => (
              <option key={account.id} value={account.id}>
                {account.name} ({account.bank_name}, {account.account_number})
              </option>
            ))}
          </SelectField>
        </div>
        <div className="col-md-4">
          <TextField
            label="Fecha de acreditación"
            name="credited_on"
            required
            type="date"
            min={latestPayment}
            max={todayInput()}
            value={form.creditedOn}
            onChange={set('creditedOn')}
            errors={errors}
            hint={`No antes del cobro más reciente (${formatDate(latestPayment)}).`}
          />
        </div>
      </div>

      <div className="table-responsive mb-3">
        <table className="table table-sm table-vcenter mb-0">
          <thead>
            <tr>
              <th>Cobro</th>
              <th className="text-end">Importe</th>
              <th>Comisión (IVA incl.)</th>
              <th>Retención IVA</th>
              <th>Retención IRE</th>
              <th className="text-end">Neto</th>
            </tr>
          </thead>
          <tbody>
            {payments.map((payment, index) => {
              const lineError = (field: string) => errors?.[`lines.${index}.${field}`]?.[0]
              const amountInput = (field: 'commission' | 'vatWithholding' | 'incomeWithholding', apiField: string, label: string) => (
                <>
                  <input
                    type="number"
                    inputMode="numeric"
                    min={0}
                    step={1}
                    className={`form-control form-control-sm${lineError(apiField) ? ' is-invalid' : ''}`}
                    aria-label={`${label} del cobro de ${formatGuarani(payment.amount)}`}
                    value={lines[index][field]}
                    onChange={(event) => setLine(index, field, event.target.value)}
                  />
                  {lineError(apiField) && <div className="invalid-feedback">{lineError(apiField)}</div>}
                </>
              )

              return (
                <tr key={payment.id}>
                  <td>
                    <div>
                      {payment.invoice_number} · {formatDate(payment.payment_date)}
                    </div>
                    <div className="small text-secondary">{[payment.customer_name, payment.reference].filter(Boolean).join(' · ')}</div>
                  </td>
                  <td className="text-end text-nowrap">{formatGuarani(payment.amount)}</td>
                  <td style={{ minWidth: '8rem' }}>{amountInput('commission', 'commission_amount', 'Comisión')}</td>
                  <td style={{ minWidth: '8rem' }}>{amountInput('vatWithholding', 'vat_withholding_amount', 'Retención de IVA')}</td>
                  <td style={{ minWidth: '8rem' }}>{amountInput('incomeWithholding', 'income_withholding_amount', 'Retención de IRE')}</td>
                  <td className="text-end text-nowrap">{netByPayment.has(payment.id) ? formatGuarani(netByPayment.get(payment.id) as string) : '—'}</td>
                </tr>
              )
            })}
          </tbody>
        </table>
      </div>

      <div className="row">
        <div className="col-md-4">
          <TextField
            label="IVA de la comisión (Gs.)"
            name="commission_vat_amount"
            type="number"
            inputMode="numeric"
            min={0}
            step={1}
            value={form.commissionVat}
            onChange={set('commissionVat')}
            errors={errors}
            hint="El que figura en la factura-liquidación."
          />
        </div>
        <div className="col-md-4">
          <TextField
            label="Importe acreditado (Gs.)"
            name="credited_amount"
            required
            type="number"
            inputMode="numeric"
            min={1}
            step={1}
            value={form.creditedAmount}
            onChange={set('creditedAmount')}
            errors={errors}
            hint="Lo que figura en el extracto."
          />
        </div>
        <div className="col-md-4">
          <dl className="row mb-0 small" aria-label="Totales calculados">
            <dt className="col-7 fw-normal text-secondary">Bruto</dt>
            <dd className="col-5 text-end mb-0">{totals ? formatGuarani(totals.gross_amount) : '—'}</dd>
            <dt className="col-7 fw-normal text-secondary">Comisión</dt>
            <dd className="col-5 text-end mb-0">{totals ? formatGuarani(totals.commission_amount) : '—'}</dd>
            <dt className="col-7 fw-normal text-secondary">Retención de IVA</dt>
            <dd className="col-5 text-end mb-0">{totals ? formatGuarani(totals.vat_withholding_amount) : '—'}</dd>
            <dt className="col-7 fw-normal text-secondary">Retención de IRE</dt>
            <dd className="col-5 text-end mb-0">{totals ? formatGuarani(totals.income_withholding_amount) : '—'}</dd>
            <dt className="col-7">Neto esperado</dt>
            <dd className="col-5 text-end mb-0 fw-bold">{totals ? formatGuarani(totals.expected_net_amount) : '—'}</dd>
            {difference !== null && Number(difference) !== 0 && (
              <>
                <dt className="col-7 fw-normal text-warning">Diferencia</dt>
                <dd className="col-5 text-end mb-0 text-warning">{formatGuarani(difference)}</dd>
              </>
            )}
          </dl>
          {previewProblem && <div className="small text-secondary mt-1">{previewProblem}</div>}
        </div>
      </div>

      <TextareaField
        label="Motivo de la diferencia"
        name="difference_reason"
        rows={2}
        maxLength={1000}
        value={form.differenceReason}
        onChange={set('differenceReason')}
        errors={errors}
        hint={
          difference === null || Number(difference) === 0
            ? 'Solo si lo acreditado no coincide con el neto esperado.'
            : 'Es obligatorio y, según la configuración del taller, puede necesitar la aprobación de otro usuario.'
        }
      />
      <TextareaField label="Notas" name="notes" rows={2} maxLength={1000} value={form.notes} onChange={set('notes')} errors={errors} />
      {errors?.lines && <div className="text-red small">{errors.lines[0]}</div>}
    </FormModal>
  )
}
