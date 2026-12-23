import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { IconCalculator, IconCheck, IconPlus, IconTrash } from '@tabler/icons-react'
import { SelectField, SwitchField, TextareaField, TextField } from '@/components/ui/FormField'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { CashSessionPicker } from '@/features/cash-sessions/CashSessionPicker'
import { ClientPicker, type ClientOption } from '@/features/clients/ClientPicker'
import { clientsApi } from '@/features/clients/api'
import type { WithholdingTax } from '@/features/invoices/api'
import { PAYMENT_BATCH_METHODS, paymentBatchesApi, type PaymentBatchMethod, type PaymentBatchPreview } from '@/features/payment-batches/api'
import { batchInvoiceIds, paymentBatchInput, type BatchForm, type BatchWithholdingForm } from '@/features/payment-batches/batchInput'
import { formatDate, formatGuarani, todayInput } from '@/lib/format'
import { useApiMutation } from '@/lib/useApiMutation'
import { isApiError, validationErrors } from '@/services/api'

const INVALIDATE = [['payment-batches'], ['payment-settlements'], ['payments'], ['invoices'], ['clients']]

let withholdingKey = 0

/**
 * Registrar un lote de pago (CON-03, sección 7 del diseño): el pagador, los datos de la transferencia o el cheque y el
 * cobro de cada una de sus facturas abiertas, con las retenciones que acompañan el pago. "Vista previa" muestra la
 * imputación que calcula la API; registrar se habilita cuando la transferencia queda imputada entera (regla 4). El
 * backend lo vuelve a comprobar todo.
 */
export function PaymentBatchFormPage() {
  const navigate = useNavigate()
  // ASE-02 (regla 13): `?client_id=` elige el pagador desde la ficha de la aseguradora; elegir otro lo reemplaza.
  const [searchParams] = useSearchParams()
  const presetClientId = Number(searchParams.get('client_id')) || null
  const presetClient = useQuery({
    queryKey: ['clients', presetClientId],
    queryFn: () => clientsApi.show(presetClientId!),
    enabled: presetClientId !== null,
  })
  const [chosenClient, setClient] = useState<ClientOption | null | undefined>(undefined)
  const client: ClientOption | null =
    chosenClient !== undefined
      ? chosenClient
      : presetClient.data
        ? { id: presetClient.data.id, name: presetClient.data.display_name, detail: presetClient.data.document_number }
        : null
  const [method, setMethod] = useState<PaymentBatchMethod>('transfer')
  const [batchDate, setBatchDate] = useState(todayInput())
  const [reference, setReference] = useState('')
  const [bank, setBank] = useState('')
  const [transferAmount, setTransferAmount] = useState('')
  const [notes, setNotes] = useState('')
  const [creditRemainder, setCreditRemainder] = useState(false)
  const [amounts, setAmounts] = useState<Record<number, string>>({})
  const [withholdings, setWithholdings] = useState<BatchWithholdingForm[]>([])
  const [cashSessionId, setCashSessionId] = useState<number | null>(null)
  // La vista previa vale para el formulario tal como estaba: cualquier cambio la descarta.
  const [preview, setPreview] = useState<PaymentBatchPreview | null>(null)

  const statement = useQuery({
    queryKey: ['clients', client?.id, 'statement', 'batch'],
    queryFn: () => clientsApi.statement(client!.id, { date_from: todayInput(), date_to: todayInput() }),
    enabled: client !== null,
  })
  const invoices = statement.data?.pending_invoices ?? []

  const form: BatchForm = {
    clientId: client?.id ?? null,
    method,
    batchDate,
    reference,
    bank,
    transferAmount,
    notes,
    amounts,
    invoiceOrder: invoices.map((invoice) => invoice.invoice_id),
    withholdings,
    creditRemainder,
  }
  const lineInvoiceIds = batchInvoiceIds(form)

  const previewMutation = useApiMutation(() => paymentBatchesApi.preview(paymentBatchInput(form)), {
    onSuccess: (result) => setPreview(result),
  })
  const register = useApiMutation(() => paymentBatchesApi.register({ ...paymentBatchInput(form), ...(cashSessionId ? { cash_session_id: cashSessionId } : {}) }), {
    invalidate: INVALIDATE,
    successMessage: 'Lote de pago registrado.',
    onSuccess: (batch) => navigate(`/payment-batches/${batch.id}`),
  })

  const error = register.error ?? previewMutation.error
  const errors = validationErrors(error)
  const lineError = (invoiceId: number, field: 'invoice_id' | 'amount') => {
    const index = lineInvoiceIds.indexOf(invoiceId)
    return index === -1 ? undefined : errors[`payments.${index}.${field}`]
  }
  // Imputada entera o, con la marca del remanente, con sobrante (COB-07, regla 4).
  const ready = preview !== null && (preview.difference_amount === '0.00' || Number(preview.credit_remainder_amount) > 0)

  const touch = <T,>(setter: (value: T) => void) => (value: T) => {
    setter(value)
    setPreview(null)
  }
  const updateWithholding = (key: number, changes: Partial<BatchWithholdingForm>) =>
    touch(setWithholdings)(withholdings.map((withholding) => (withholding.key === key ? { ...withholding, ...changes } : withholding)))

  const changeClient = (option: ClientOption | null) => {
    setClient(option)
    setAmounts({})
    setWithholdings([])
    setPreview(null)
  }

  return (
    <>
      <PageHeader pretitle="Caja" title="Registrar lote de pago" />
      <PageBody>
        <form
          onSubmit={(event) => {
            event.preventDefault()
            if (ready) register.mutate()
          }}
        >
          <div className="card mb-3">
            <div className="card-header">
              <h3 className="card-title">Transferencia o cheque</h3>
            </div>
            <div className="card-body">
              <div className="row">
                <div className="col-lg-6">
                  <ClientPicker label="Pagador" required value={client} onChange={changeClient} error={errors.client_id} />
                  <div className="small text-secondary mb-3">
                    El cliente, o el cliente vinculado de la aseguradora: el lote paga facturas de un solo pagador.
                  </div>
                </div>
                <div className="col-sm-6 col-lg-3">
                  <SelectField
                    label="Medio"
                    name="method"
                    required
                    value={method}
                    onChange={(event) => touch(setMethod)(event.target.value as PaymentBatchMethod)}
                    errors={errors}
                  >
                    {Object.entries(PAYMENT_BATCH_METHODS).map(([value, label]) => (
                      <option key={value} value={value}>
                        {label}
                      </option>
                    ))}
                  </SelectField>
                </div>
                <div className="col-sm-6 col-lg-3">
                  <TextField
                    label="Fecha"
                    name="batch_date"
                    type="date"
                    required
                    max={todayInput()}
                    value={batchDate}
                    onChange={(event) => touch(setBatchDate)(event.target.value)}
                    errors={errors}
                  />
                </div>
                <div className="col-sm-6 col-lg-4">
                  <TextField
                    label={method === 'check' ? 'Número de cheque' : 'Número de operación'}
                    name="reference"
                    required
                    maxLength={100}
                    value={reference}
                    onChange={(event) => touch(setReference)(event.target.value)}
                    errors={errors}
                  />
                </div>
                <div className="col-sm-6 col-lg-4">
                  <TextField
                    label="Banco"
                    name="bank"
                    required={method === 'check'}
                    maxLength={100}
                    value={bank}
                    onChange={(event) => touch(setBank)(event.target.value)}
                    errors={errors}
                  />
                </div>
                <div className="col-sm-6 col-lg-4">
                  <TextField
                    label="Importe de la transferencia (Gs.)"
                    name="transfer_amount"
                    type="number"
                    inputMode="numeric"
                    required
                    min={1}
                    step={1}
                    value={transferAmount}
                    onChange={(event) => touch(setTransferAmount)(event.target.value)}
                    errors={errors}
                    hint="Lo que mandó el pagador: se imputa entero a sus facturas."
                  />
                </div>
              </div>
              <TextareaField label="Notas" name="notes" rows={2} maxLength={1000} value={notes} onChange={(event) => setNotes(event.target.value)} errors={errors} />
              <SwitchField
                label="Lo que sobre queda como saldo a favor del pagador"
                name="credit_remainder"
                checked={creditRemainder}
                onChange={touch(setCreditRemainder)}
                errors={errors}
                hint="Para un pago de más o una transferencia que no se sabe imputar todavía: con la marca, el lote puede tener una sola factura o ninguna."
              />
              <CashSessionPicker cash={false} value={cashSessionId} onChange={setCashSessionId} errors={errors} />
            </div>
          </div>

          {client && (
            <div className="card mb-3">
              <div className="card-header">
                <h3 className="card-title">Facturas abiertas de {client.name}</h3>
              </div>
              {statement.isLoading ? (
                <div className="card-body">
                  <LoadingState />
                </div>
              ) : statement.error ? (
                <div className="card-body">
                  <ErrorState error={statement.error} onRetry={() => void statement.refetch()} />
                </div>
              ) : invoices.length === 0 ? (
                <div className="card-body text-secondary">El pagador no tiene facturas con saldo.</div>
              ) : (
                <div className="table-responsive">
                  <table className="table table-vcenter card-table">
                    <thead>
                      <tr>
                        <th>Factura</th>
                        <th>Vence</th>
                        <th className="text-end">Saldo (IVA incl.)</th>
                        <th className="text-end" style={{ width: '12rem' }}>
                          Cobro (Gs.)
                        </th>
                        <th className="text-end">Retenciones</th>
                        <th className="text-end">Saldo después</th>
                      </tr>
                    </thead>
                    <tbody>
                      {invoices.map((invoice) => {
                        const row = preview?.invoices.find((line) => line.invoice_id === invoice.invoice_id)
                        const amountErrors = [...(lineError(invoice.invoice_id, 'invoice_id') ?? []), ...(lineError(invoice.invoice_id, 'amount') ?? [])]
                        return (
                          <tr key={invoice.invoice_id}>
                            <td>
                              <Link to={`/invoices/${invoice.invoice_id}`}>{invoice.number ?? `#${invoice.invoice_id}`}</Link>
                              <div className="small text-secondary">
                                {formatDate(invoice.issue_date)} · {invoice.condition}
                              </div>
                              {invoice.claim_code && <div className="small text-secondary">Siniestro {invoice.claim_number ?? invoice.claim_code}</div>}
                            </td>
                            <td className="text-nowrap">
                              {formatDate(invoice.due_date)}
                              {invoice.days_overdue > 0 && <div className="small text-danger">{invoice.days_overdue} día(s) de atraso</div>}
                            </td>
                            <td className="text-end text-nowrap">{formatGuarani(invoice.balance)}</td>
                            <td>
                              <input
                                type="number"
                                inputMode="numeric"
                                min={1}
                                step={1}
                                className={`form-control text-end${amountErrors.length > 0 ? ' is-invalid' : ''}`}
                                aria-label={`Cobro de la factura ${invoice.number}`}
                                value={amounts[invoice.invoice_id] ?? ''}
                                onChange={(event) => touch(setAmounts)({ ...amounts, [invoice.invoice_id]: event.target.value })}
                              />
                              {amountErrors.map((message) => (
                                <div key={message} className="invalid-feedback d-block">
                                  {message}
                                </div>
                              ))}
                            </td>
                            <td className="text-end text-nowrap">{row ? formatGuarani(row.withholding_amount) : '—'}</td>
                            <td className="text-end text-nowrap">{row ? <strong>{formatGuarani(row.balance_after)}</strong> : '—'}</td>
                          </tr>
                        )
                      })}
                    </tbody>
                  </table>
                </div>
              )}
              {errors.payments && <div className="card-body pt-0 text-danger small">{errors.payments.join(' ')}</div>}
            </div>
          )}

          {client && invoices.length > 0 && (
            <WithholdingsCard
              withholdings={withholdings}
              invoices={invoices.filter((invoice) => lineInvoiceIds.includes(invoice.invoice_id))}
              errors={errors}
              onAdd={() =>
                touch(setWithholdings)([
                  ...withholdings,
                  {
                    key: ++withholdingKey,
                    invoiceId: String(lineInvoiceIds[0] ?? ''),
                    tax: 'vat',
                    amount: '',
                    certificateNumber: '',
                    certificateStampNumber: '',
                    withholdingDate: batchDate,
                  },
                ])
              }
              onChange={updateWithholding}
              onRemove={(key) => touch(setWithholdings)(withholdings.filter((withholding) => withholding.key !== key))}
            />
          )}

          {isApiError(error) && (
            <div className="alert alert-danger" role="alert">
              {error.message}
            </div>
          )}

          {preview && <PreviewSummary preview={preview} />}

          <div className="d-flex flex-wrap gap-2 justify-content-end">
            <Link to="/payment-batches" className="btn btn-link link-secondary me-auto">
              Cancelar
            </Link>
            <button
              type="button"
              className="btn btn-outline-primary"
              disabled={client === null || (lineInvoiceIds.length === 0 && !creditRemainder) || previewMutation.isPending}
              onClick={() => {
                register.reset()
                previewMutation.mutate()
              }}
            >
              <IconCalculator size={18} className="me-1" aria-hidden="true" />
              Vista previa
            </button>
            <button type="submit" className="btn btn-primary" disabled={!ready || register.isPending}>
              <IconCheck size={18} className="me-1" aria-hidden="true" />
              Registrar lote
            </button>
          </div>
          {!ready && (
            <div className="small text-secondary text-end mt-2">
              Registrar se habilita cuando la vista previa imputa la transferencia entera a las facturas, o con sobrante si está
              marcado que quede como saldo a favor.
            </div>
          )}
        </form>
      </PageBody>
    </>
  )
}

function PreviewSummary({ preview }: { preview: PaymentBatchPreview }) {
  const difference = preview.difference_amount === null ? null : Number(preview.difference_amount)

  return (
    <div className={`alert ${difference === 0 || Number(preview.credit_remainder_amount) > 0 ? 'alert-success' : 'alert-warning'}`} role="status" aria-label="Vista previa del lote">
      <div>
        Cobros: <strong>{formatGuarani(preview.payments_total)}</strong>
        {Number(preview.withholdings_total) > 0 && <> · Retenciones: {formatGuarani(preview.withholdings_total)}</>}
        {preview.transfer_amount !== null && <> · Transferencia: {formatGuarani(preview.transfer_amount)}</>}
      </div>
      {Number(preview.credit_remainder_amount) > 0 ? (
        <div>
          Sobran <strong>{formatGuarani(preview.credit_remainder_amount)}</strong>: quedan como saldo a favor del pagador, para
          aplicar a otra factura o devolver.
        </div>
      ) : difference === null ? (
        <div>Cargue el importe de la transferencia para compararla con los cobros.</div>
      ) : difference === 0 ? (
        <div>La transferencia queda imputada entera.</div>
      ) : difference > 0 ? (
        <div>
          Falta imputar <strong>{formatGuarani(preview.difference_amount)}</strong>: un lote se registra con la transferencia
          imputada entera a sus facturas.
        </div>
      ) : (
        <div>
          Los cobros superan la transferencia en <strong>{formatGuarani(Math.abs(difference))}</strong>.
        </div>
      )}
    </div>
  )
}

interface WithholdingsCardProps {
  withholdings: BatchWithholdingForm[]
  invoices: { invoice_id: number; number: string | null }[]
  errors: Record<string, string[]>
  onAdd: () => void
  onChange: (key: number, changes: Partial<BatchWithholdingForm>) => void
  onRemove: (key: number) => void
}

function WithholdingsCard({ withholdings, invoices, errors, onAdd, onChange, onRemove }: WithholdingsCardProps) {
  return (
    <div className="card mb-3">
      <div className="card-header">
        <h3 className="card-title">Retenciones</h3>
        <div className="card-actions">
          <button type="button" className="btn btn-sm btn-outline-primary" disabled={invoices.length === 0} onClick={onAdd}>
            <IconPlus size={16} className="me-1" aria-hidden="true" />
            Agregar retención
          </button>
        </div>
      </div>
      {withholdings.length === 0 ? (
        <div className="card-body text-secondary small">
          Sin retenciones. Si el pagador mandó comprobantes de retención con la transferencia, cárguelos acá: cancelan saldo
          sin mover dinero. Solo en facturas a crédito.
        </div>
      ) : (
        <div className="card-body">
          {withholdings.map((withholding, index) => {
            const field = (name: string) => `withholdings.${index}.${name}`
            // Solo el error de esta línea: un arreglo vacío marcaría el campo como inválido.
            const lineErrors = (name: string) => (errors[field(name)] ? { [name]: errors[field(name)] } : {})
            return (
              <div key={withholding.key} className="row g-2 align-items-end border-bottom pb-2 mb-2">
                <div className="col-md-4">
                  <SelectField
                    label="Factura"
                    name="invoice_id"
                    required
                    value={withholding.invoiceId}
                    onChange={(event) => onChange(withholding.key, { invoiceId: event.target.value })}
                    errors={lineErrors('invoice_id')}
                  >
                    {invoices.map((invoice) => (
                      <option key={invoice.invoice_id} value={invoice.invoice_id}>
                        {invoice.number}
                      </option>
                    ))}
                  </SelectField>
                </div>
                <div className="col-md-3">
                  <SelectField
                    label="Impuesto"
                    name="tax"
                    required
                    value={withholding.tax}
                    onChange={(event) => onChange(withholding.key, { tax: event.target.value as WithholdingTax })}
                    errors={lineErrors('tax')}
                  >
                    <option value="vat">IVA</option>
                    <option value="income">Renta</option>
                  </SelectField>
                </div>
                <div className="col-md-5">
                  <TextField
                    label="Importe (Gs.)"
                    name="amount"
                    type="number"
                    inputMode="numeric"
                    required
                    min={1}
                    step={1}
                    value={withholding.amount}
                    onChange={(event) => onChange(withholding.key, { amount: event.target.value })}
                    errors={lineErrors('amount')}
                  />
                </div>
                <div className="col-md-4">
                  <TextField
                    label="Comprobante"
                    name="certificate_number"
                    required
                    maxLength={30}
                    value={withholding.certificateNumber}
                    onChange={(event) => onChange(withholding.key, { certificateNumber: event.target.value })}
                    errors={lineErrors('certificate_number')}
                  />
                </div>
                <div className="col-md-3">
                  <TextField
                    label="Timbrado"
                    name="certificate_stamp_number"
                    required
                    maxLength={30}
                    value={withholding.certificateStampNumber}
                    onChange={(event) => onChange(withholding.key, { certificateStampNumber: event.target.value })}
                    errors={lineErrors('certificate_stamp_number')}
                  />
                </div>
                <div className="col-md-5 d-flex gap-1 align-items-end">
                  <div className="flex-fill">
                    <TextField
                      label="Fecha"
                      name="withholding_date"
                      type="date"
                      required
                      max={todayInput()}
                      value={withholding.withholdingDate}
                      onChange={(event) => onChange(withholding.key, { withholdingDate: event.target.value })}
                      errors={lineErrors('withholding_date')}
                    />
                  </div>
                  <button type="button" className="btn btn-icon btn-ghost-danger mb-3" aria-label="Quitar la retención" onClick={() => onRemove(withholding.key)}>
                    <IconTrash size={18} aria-hidden="true" />
                  </button>
                </div>
              </div>
            )
          })}
        </div>
      )}
    </div>
  )
}
