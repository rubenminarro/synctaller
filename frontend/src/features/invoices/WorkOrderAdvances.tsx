import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { IconCashBanknote, IconPlus } from '@tabler/icons-react'
import { FormModal } from '@/components/ui/FormModal'
import { SelectField, TextField } from '@/components/ui/FormField'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { advanceInvoiceInput, advanceInvoicesApi, INVOICE_PAYMENT_STATUS, INVOICE_STATUS, TAX_RATES } from '@/features/invoices/api'
import type { WorkOrder } from '@/features/work-orders/api'
import { formatGuarani } from '@/lib/format'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

/**
 * Facturas de anticipo de la OT (COB-08, reglas 6.54): se emiten antes de la factura final y esta va por la diferencia.
 * La lista llega con `invoices.show`; el botón, con `invoices.store` y algún responsable sin su factura final.
 */
export function WorkOrderAdvances({ workOrder }: { workOrder: WorkOrder }) {
  const { can } = useAuth()
  const [creating, setCreating] = useState(false)
  const advances = workOrder.advance_invoices
  const clients = workOrder.advance_clients ?? []
  const canCreate = can('invoices.store') && workOrder.status.value !== 'cancelled' && clients.length > 0

  if (advances === undefined || (advances.length === 0 && !canCreate)) return null

  return (
    <div className="card mt-3">
      <div className="card-header">
        <h3 className="card-title">Anticipos</h3>
        {canCreate && (
          <div className="card-actions">
            <button type="button" className="btn btn-sm btn-outline-primary" onClick={() => setCreating(true)}>
              <IconPlus size={16} className="me-1" aria-hidden="true" />
              Factura de anticipo
            </button>
          </div>
        )}
      </div>
      {advances.length === 0 ? (
        <div className="card-body text-secondary small">
          Sin anticipos. Una factura de anticipo se descuenta después en la factura final del mismo cliente.
        </div>
      ) : (
        <div className="list-group list-group-flush">
          {advances.map((advance) => (
            <div key={advance.id} className="list-group-item d-flex align-items-center gap-2">
              <IconCashBanknote size={20} className="text-secondary" aria-hidden="true" />
              <div className="flex-fill">
                <Link to={`/invoices/${advance.id}`}>{advance.number ?? 'En borrador'}</Link>
                <div className="small">{advance.customer_name}</div>
                <div className="small text-secondary">
                  {formatGuarani(advance.total)} (IVA incluido)
                  {advance.status.value === 'issued' && ` · saldo ${formatGuarani(advance.balance)}`}
                </div>
                {advance.deducted_in && (
                  <div className="small text-secondary">
                    Descontado en <Link to={`/invoices/${advance.deducted_in.id}`}>{advance.deducted_in.number ?? 'la factura en borrador'}</Link>
                  </div>
                )}
              </div>
              <div className="d-flex flex-column align-items-end gap-1">
                <StatusBadge value={advance.status.value} map={INVOICE_STATUS} />
                {advance.payment_status && <StatusBadge value={advance.payment_status} map={INVOICE_PAYMENT_STATUS} />}
              </div>
            </div>
          ))}
        </div>
      )}
      {creating && <AdvanceInvoiceModal workOrder={workOrder} clients={clients} onClose={() => setCreating(false)} />}
    </div>
  )
}

/** Importe con IVA incluido; la base y el IVA los calcula el backend. Se crea en borrador. */
export function AdvanceInvoiceModal({
  workOrder,
  clients,
  onClose,
}: {
  workOrder: Pick<WorkOrder, 'id' | 'code'>
  clients: { id: number; name: string }[]
  onClose: () => void
}) {
  const navigate = useNavigate()
  const [clientId, setClientId] = useState(clients.length === 1 ? String(clients[0].id) : '')
  const [amount, setAmount] = useState('')
  const [taxRate, setTaxRate] = useState('')
  const [description, setDescription] = useState('')

  const mutation = useApiMutation(() => advanceInvoicesApi.create(workOrder.id, advanceInvoiceInput({ clientId, amount, taxRate, description })), {
    invalidate: [['invoices'], ['work-orders'], ['advance-invoices']],
    successMessage: 'Factura de anticipo generada en borrador.',
    onSuccess: (created) => {
      onClose()
      navigate(`/invoices/${created.id}`)
    },
  })
  const errors = validationErrors(mutation.error)

  return (
    <FormModal
      title={`Factura de anticipo · ${workOrder.code}`}
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
      submitLabel="Generar borrador"
    >
      <p className="text-secondary">
        Se crea en borrador; al emitirla, la factura final de la OT de ese cliente la descuenta y va por la diferencia.
      </p>
      <SelectField label="Cliente" name="client_id" required value={clientId} onChange={(event) => setClientId(event.target.value)} errors={errors}>
        <option value="">Elegir…</option>
        {clients.map((client) => (
          <option key={client.id} value={client.id}>
            {client.name}
          </option>
        ))}
      </SelectField>
      <div className="row">
        <div className="col-7">
          <TextField
            label="Importe (Gs., IVA incluido)"
            name="amount"
            type="number"
            inputMode="numeric"
            required
            min={1}
            step={1}
            value={amount}
            onChange={(event) => setAmount(event.target.value)}
            errors={errors}
          />
        </div>
        <div className="col-5">
          <SelectField label="IVA" name="tax_rate" value={taxRate} onChange={(event) => setTaxRate(event.target.value)} errors={errors}>
            <option value="">Por defecto</option>
            {Object.entries(TAX_RATES).map(([value, label]) => (
              <option key={value} value={value}>
                {label}
              </option>
            ))}
          </SelectField>
        </div>
      </div>
      <TextField
        label="Descripción"
        name="description"
        maxLength={255}
        value={description}
        onChange={(event) => setDescription(event.target.value)}
        errors={errors}
        hint={`Vacía: "Anticipo ${workOrder.code}".`}
      />
    </FormModal>
  )
}
