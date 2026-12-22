import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { SelectField, TextareaField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { useAuth } from '@/features/auth/useAuth'
import { bankAccountsApi } from '@/features/bank-accounts/api'
import { CashSessionPicker } from '@/features/cash-sessions/CashSessionPicker'
import { useCurrentCashSessions } from '@/features/cash-sessions/useCurrentCashSessions'
import { CLIENT_REFUND_METHODS, CREDIT_INVALIDATE, clientCreditsApi, refundBody, type ClientCredit, type ClientRefundMethod } from '@/features/client-credits/api'
import { invoicesApi } from '@/features/invoices/api'
import { formatDate, formatGuarani, todayInput } from '@/lib/format'
import { nullIfEmpty, toInput, toNumber } from '@/lib/forms'
import { toast } from '@/lib/toast'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

const roundedAvailable = (credit: ClientCredit) => Math.round(Number(credit.available))

/**
 * Aplicar un saldo a favor a una factura emitida del mismo cliente (COB-07, reglas 6 a 8). No es un cobro: no entra a
 * la caja ni lleva recibo. Los topes (disponible y saldo de la factura) los vuelve a comprobar la API.
 */
export function ApplyCreditModal({ credit, onClose }: { credit: ClientCredit; onClose: () => void }) {
  const [invoiceId, setInvoiceId] = useState('')
  const [amount, setAmount] = useState(toInput(roundedAvailable(credit)))
  const [date, setDate] = useState(todayInput())
  const [notes, setNotes] = useState('')

  const params = { client_id: credit.client?.id ?? 0, status: 'issued', per_page: 100 }
  const invoices = useQuery({ queryKey: ['invoices', 'list', params], queryFn: () => invoicesApi.list(params) })
  const payable = (invoices.data?.items ?? []).filter((invoice) => Number(invoice.balance) > 0)
  const selected = payable.find((invoice) => String(invoice.id) === invoiceId)

  const mutation = useApiMutation(
    () => clientCreditsApi.apply(credit.id, { invoice_id: toNumber(invoiceId), amount: toNumber(amount), application_date: date, notes: nullIfEmpty(notes) }),
    { invalidate: CREDIT_INVALIDATE, successMessage: 'Saldo a favor aplicado a la factura.', onSuccess: onClose },
  )
  const errors = validationErrors(mutation.error)

  return (
    <FormModal title={`Aplicar el saldo ${credit.code}`} onClose={onClose} onSubmit={() => mutation.mutate()} isSubmitting={mutation.isPending} submitLabel="Aplicar">
      <p className="text-secondary">
        Disponible: <strong>{formatGuarani(credit.available)}</strong> de {credit.client?.display_name}. Baja el saldo de la
        factura sin movimiento de dinero.
      </p>
      <SelectField
        label="Factura"
        name="invoice_id"
        required
        autoFocus
        value={invoiceId}
        onChange={(event) => {
          setInvoiceId(event.target.value)
          const invoice = payable.find((item) => String(item.id) === event.target.value)
          if (invoice) setAmount(toInput(Math.min(roundedAvailable(credit), Math.round(Number(invoice.balance)))))
        }}
        errors={errors}
        hint={invoices.data && payable.length === 0 ? 'El cliente no tiene facturas emitidas con saldo.' : undefined}
      >
        <option value="">Elegir…</option>
        {payable.map((invoice) => (
          <option key={invoice.id} value={invoice.id}>
            {invoice.number} · {formatDate(invoice.issue_date)} · saldo {formatGuarani(invoice.balance)}
          </option>
        ))}
      </SelectField>
      <div className="row">
        <div className="col-md-6">
          <TextField
            label="Importe (Gs.)"
            name="amount"
            required
            type="number"
            inputMode="numeric"
            min={1}
            step={1}
            value={amount}
            onChange={(event) => setAmount(event.target.value)}
            errors={errors}
            hint={selected ? `Hasta ${formatGuarani(Math.min(roundedAvailable(credit), Number(selected.balance)))}.` : undefined}
          />
        </div>
        <div className="col-md-6">
          <TextField
            label="Fecha"
            name="application_date"
            required
            type="date"
            min={credit.credit_date}
            max={todayInput()}
            value={date}
            onChange={(event) => setDate(event.target.value)}
            errors={errors}
          />
        </div>
      </div>
      <TextareaField label="Notas" name="notes" rows={2} maxLength={1000} value={notes} onChange={(event) => setNotes(event.target.value)} errors={errors} />
    </FormModal>
  )
}

/**
 * Devolver dinero de un saldo a favor (COB-07, reglas 9 a 12). En efectivo sale de una caja abierta, siempre; por
 * transferencia o cheque, de una cuenta del taller. Según la política del taller puede quedar pendiente de aprobación.
 */
export function RefundModal({ credit, onClose }: { credit: ClientCredit; onClose: () => void }) {
  const { can } = useAuth()
  const [amount, setAmount] = useState(toInput(roundedAvailable(credit)))
  const [method, setMethod] = useState<ClientRefundMethod>('transfer')
  const [date, setDate] = useState(todayInput())
  const [bankAccountId, setBankAccountId] = useState('')
  const [reference, setReference] = useState('')
  const [reason, setReason] = useState('')
  const [cashSessionId, setCashSessionId] = useState<number | null>(null)
  const cash = method === 'cash'

  const sessions = useCurrentCashSessions()
  const accounts = useQuery({
    queryKey: ['bank-accounts', { is_active: 1, per_page: 100 }],
    queryFn: () => bankAccountsApi.list({ is_active: 1, per_page: 100 }),
    enabled: !cash,
  })

  const mutation = useApiMutation(
    () =>
      clientCreditsApi.refund(
        credit.id,
        refundBody({ amount: toNumber(amount), method, refund_date: date, bank_account_id: toNumber(bankAccountId), reference, reason, cash_session_id: cash ? cashSessionId : null }),
      ),
    {
      invalidate: CREDIT_INVALIDATE,
      onSuccess: (outcome) => {
        toast.success(outcome.pending ? 'La devolución quedó pendiente de aprobación: la debe aprobar otro usuario.' : `Devolución ${outcome.data.code} registrada.`)
        if (!outcome.pending && can('client-credits.show')) void clientCreditsApi.refundPdf(outcome.data).catch(() => undefined)
        onClose()
      },
    },
  )
  const errors = validationErrors(mutation.error)
  const noSession = cash && sessions.data !== undefined && sessions.data.sessions.length === 0

  return (
    <FormModal title={`Devolver dinero del saldo ${credit.code}`} onClose={onClose} onSubmit={() => mutation.mutate()} isSubmitting={mutation.isPending} submitLabel="Devolver" size="lg">
      <p className="text-secondary">
        Disponible: <strong>{formatGuarani(credit.available)}</strong> de {credit.client?.display_name}. Se imprime una
        constancia para la firma del cliente.
      </p>
      <div className="row">
        <div className="col-md-4">
          <SelectField label="Medio" name="method" required value={method} onChange={(event) => setMethod(event.target.value as ClientRefundMethod)} errors={errors}>
            {Object.entries(CLIENT_REFUND_METHODS).map(([value, label]) => (
              <option key={value} value={value}>
                {label}
              </option>
            ))}
          </SelectField>
        </div>
        <div className="col-md-4">
          <TextField label="Importe (Gs.)" name="amount" required type="number" inputMode="numeric" min={1} step={1} value={amount} onChange={(event) => setAmount(event.target.value)} errors={errors} />
        </div>
        <div className="col-md-4">
          <TextField label="Fecha" name="refund_date" required type="date" min={credit.credit_date} max={todayInput()} value={date} onChange={(event) => setDate(event.target.value)} errors={errors} />
        </div>
      </div>
      {cash ? (
        noSession ? (
          <div className="alert alert-warning py-2" role="alert">
            Una devolución en efectivo sale de una caja abierta y no tiene ninguna.
            {can('cash-sessions.index') && (
              <>
                {' '}
                Ábrala en <Link to="/cash-sessions">Caja</Link>.
              </>
            )}
          </div>
        ) : (
          <CashSessionPicker cash value={cashSessionId} onChange={setCashSessionId} errors={errors} />
        )
      ) : (
        <div className="row">
          <div className="col-md-6">
            <SelectField label="Cuenta del taller" name="bank_account_id" required value={bankAccountId} onChange={(event) => setBankAccountId(event.target.value)} errors={errors}>
              <option value="">Elegir…</option>
              {accounts.data?.items.map((account) => (
                <option key={account.id} value={account.id}>
                  {account.name} ({account.bank_name}, {account.account_number})
                </option>
              ))}
            </SelectField>
          </div>
          <div className="col-md-6">
            <TextField label={method === 'check' ? 'Número de cheque' : 'Referencia'} name="reference" required maxLength={100} value={reference} onChange={(event) => setReference(event.target.value)} errors={errors} />
          </div>
        </div>
      )}
      <TextareaField label="Motivo" name="reason" required rows={2} maxLength={1000} value={reason} onChange={(event) => setReason(event.target.value)} errors={errors} />
    </FormModal>
  )
}
