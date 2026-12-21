import { useState } from 'react'
import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconBan, IconCheck, IconCreditCardPay, IconReportAnalytics, IconX } from '@tabler/icons-react'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { SelectField, TextareaField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { IconButton } from '@/components/ui/IconButton'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { bankAccountsApi } from '@/features/bank-accounts/api'
import {
  PAYMENT_SETTLEMENT_STATUS,
  paymentSettlementsApi,
  type PaymentSettlement,
  type PendingSettlementPayment,
} from '@/features/payment-settlements/api'
import { CardSettlementModal } from '@/features/payment-settlements/CardSettlementModal'
import { CardSettlementsTable } from '@/features/payment-settlements/CardSettlements'
import { PendingBatchesTable } from '@/features/payment-batches/PaymentBatchesPage'
import { settlementConfirmInput } from '@/features/payment-settlements/settlementInput'
import { ReconciledBadge } from '@/features/reconciliation/ReconciledBadge'
import { cancellationReasonText, type CancellationInput } from '@/lib/cancellation'
import { cx } from '@/lib/cx'
import { formatDate, formatGuarani, todayInput } from '@/lib/format'
import { toNumber, toInput } from '@/lib/forms'
import { toast } from '@/lib/toast'
import { useApiMutation } from '@/lib/useApiMutation'
import { useListParams } from '@/lib/useListParams'
import { validationErrors } from '@/services/api'

type Tab = 'pending' | 'settlements' | 'cards'

const INVALIDATE = [['payment-settlements'], ['card-settlements'], ['payments'], ['invoices'], ['operation-approvals']]

/**
 * Acreditación de los cobros (CON-02a y CON-02b): confirmar que el dinero de una transferencia o un cheque llegó a una
 * cuenta del taller, o rechazarlo si no llegó. Nunca cambia el cobro ni el saldo de la factura. Los cobros con tarjeta
 * se acreditan juntos con la liquidación de la procesadora (pestaña "Liquidaciones de tarjeta").
 */
export function PaymentSettlementsPage() {
  const { can } = useAuth()
  const [tab, setTab] = useState<Tab>('pending')

  return (
    <>
      <PageHeader
        pretitle="Caja"
        title="Acreditaciones"
        actions={
          can('reports.settlements') && (
            <Link to="/reports?report=settlements&view=pending" className="btn btn-outline-primary">
              <IconReportAnalytics size={18} className="me-1" aria-hidden="true" />
              Ver reporte
            </Link>
          )
        }
      />
      <PageBody>
        <ul className="nav nav-tabs mb-3" role="tablist">
          {(
            [
              ['pending', 'Pendientes'],
              ['settlements', 'Acreditaciones'],
              ['cards', 'Liquidaciones de tarjeta'],
            ] as const
          ).map(([value, label]) => (
            <li key={value} className="nav-item" role="presentation">
              <button
                type="button"
                role="tab"
                aria-selected={tab === value}
                className={cx('nav-link', tab === value && 'active')}
                onClick={() => setTab(value)}
              >
                {label}
              </button>
            </li>
          ))}
        </ul>
        {tab === 'pending' && (
          <>
            {/* CON-03, regla 12: cada lote de pago es una fila; sus cobros no figuran sueltos. */}
            {can('payment-batches.index') && <PendingBatchesTable />}
            <PendingTable />
          </>
        )}
        {tab === 'settlements' && <SettlementsTable />}
        {tab === 'cards' && <CardSettlementsTable />}
      </PageBody>
    </>
  )
}

function InvoiceCell({ invoiceId, number, customer }: { invoiceId?: number; number?: string | null; customer?: string | null }) {
  return (
    <>
      {invoiceId ? <Link to={`/invoices/${invoiceId}`}>{number ?? 'Factura'}</Link> : number}
      {customer && <div className="small text-secondary">{customer}</div>}
    </>
  )
}

function PendingTable() {
  const { can } = useAuth()
  const list = useListParams()
  const [method, setMethod] = useState('')
  const [confirming, setConfirming] = useState<PendingSettlementPayment | null>(null)
  const [rejecting, setRejecting] = useState<PendingSettlementPayment | null>(null)
  // CON-02b: cobros con tarjeta elegidos para una liquidación (se conservan al cambiar de página).
  const [selected, setSelected] = useState<Map<number, PendingSettlementPayment>>(new Map())
  const [settlingCards, setSettlingCards] = useState(false)
  const canSettleCards = can('payment-settlements.confirm')
  const toggle = (payment: PendingSettlementPayment) =>
    setSelected((current) => {
      const next = new Map(current)
      if (next.has(payment.id)) next.delete(payment.id)
      else next.set(payment.id, payment)
      return next
    })

  const params = { ...list.params, method }
  const query = useQuery({
    queryKey: ['payment-settlements', 'pending', params],
    queryFn: () => paymentSettlementsApi.pending(params),
    placeholderData: keepPreviousData,
  })

  const reject = useApiMutation((reason: string) => paymentSettlementsApi.reject(rejecting!.id, reason), {
    invalidate: INVALIDATE,
    successMessage: 'Rechazo registrado. El cobro sigue registrado hasta que el administrador lo anule.',
    onSuccess: () => setRejecting(null),
  })

  const columns: Column<PendingSettlementPayment>[] = [
    ...(canSettleCards
      ? [
          {
            key: 'select',
            header: <span className="visually-hidden">Elegir para la liquidación</span>,
            className: 'w-1',
            render: (payment: PendingSettlementPayment) =>
              payment.method.value === 'card' && (
                <input
                  type="checkbox"
                  className="form-check-input m-0"
                  aria-label={`Elegir para la liquidación el cobro de ${formatGuarani(payment.amount)} de la factura ${payment.invoice_number}`}
                  checked={selected.has(payment.id)}
                  onChange={() => toggle(payment)}
                />
              ),
          },
        ]
      : []),
    {
      key: 'date',
      header: 'Fecha del cobro',
      className: 'text-nowrap',
      render: (payment) => (
        <>
          <div>{formatDate(payment.payment_date)}</div>
          <div className="small text-secondary">{payment.pending_days === 0 ? 'hoy' : `hace ${payment.pending_days} día(s)`}</div>
        </>
      ),
    },
    {
      key: 'invoice',
      header: 'Factura',
      render: (payment) => <InvoiceCell invoiceId={payment.invoice_id} number={payment.invoice_number} customer={payment.customer_name} />,
    },
    {
      key: 'method',
      header: 'Medio',
      render: (payment) => (
        <>
          <div>{payment.method.label}</div>
          <div className="small text-secondary">{[payment.reference, payment.bank, payment.receipt_number].filter(Boolean).join(' · ')}</div>
        </>
      ),
    },
    { key: 'amount', header: 'Importe', className: 'text-end text-nowrap', render: (payment) => formatGuarani(payment.amount) },
    {
      key: 'actions',
      header: <span className="visually-hidden">Acciones</span>,
      className: 'w-1 text-nowrap',
      render: (payment) => (
        <>
          {payment.method.value === 'card' ? (
            <span className="small text-secondary me-2">Elegir y registrar la liquidación</span>
          ) : (
            can('payment-settlements.confirm') && (
              <IconButton label={`Confirmar la acreditación del cobro de ${formatGuarani(payment.amount)}`} icon={IconCheck} onClick={() => setConfirming(payment)} />
            )
          )}
          {can('payment-settlements.reject') && (
            <IconButton label={`Rechazar: el cobro de ${formatGuarani(payment.amount)} no llegó`} icon={IconX} variant="danger" onClick={() => setRejecting(payment)} />
          )}
        </>
      ),
    },
  ]

  return (
    <>
      <DataTable
        columns={columns}
        rows={query.data?.items}
        rowKey={(payment) => payment.id}
        isLoading={query.isFetching}
        error={query.error}
        onRetry={() => void query.refetch()}
        pagination={query.data?.pagination}
        onPageChange={list.setPage}
        emptyMessage="No hay cobros pendientes de acreditar."
        search={{ value: list.searchInput, onChange: list.setSearchInput, placeholder: 'Factura, recibo, cliente o referencia…' }}
        toolbar={
          <>
            <select
              className="form-select form-select-sm w-auto"
              aria-label="Filtrar por medio"
              value={method}
              onChange={(event) => {
                setMethod(event.target.value)
                list.setPage(1)
              }}
            >
              <option value="">Todos los medios</option>
              <option value="transfer">Transferencia</option>
              <option value="check">Cheque</option>
              <option value="card">Tarjeta</option>
            </select>
            {canSettleCards && (
              <button type="button" className="btn btn-sm btn-primary" disabled={selected.size === 0} onClick={() => setSettlingCards(true)}>
                <IconCreditCardPay size={16} className="me-1" aria-hidden="true" />
                Registrar liquidación{selected.size > 0 && ` (${selected.size})`}
              </button>
            )}
          </>
        }
      />
      <div className="small text-secondary mt-2">
        Cobros por transferencia, cheque o tarjeta que todavía no figuran acreditados en una cuenta del taller, los más
        antiguos primero. Acreditar no cambia el cobro ni el saldo de la factura. Los cobros con tarjeta se eligen y se
        acreditan juntos con la liquidación de la procesadora.
      </div>
      {settlingCards && (
        <CardSettlementModal
          payments={[...selected.values()]}
          onClose={() => setSettlingCards(false)}
          onRegistered={() => setSelected(new Map())}
        />
      )}
      {confirming && <ConfirmSettlementModal payment={confirming} onClose={() => setConfirming(null)} />}
      <ConfirmDialog
        open={rejecting !== null}
        title="Rechazar la acreditación"
        message={
          rejecting && (
            <>
              El cobro de <strong>{formatGuarani(rejecting.amount)}</strong> ({rejecting.method.label}) de la factura{' '}
              {rejecting.invoice_number} no llegó. El cobro sigue registrado y la factura sigue figurando cobrada hasta que
              el administrador anule el cobro; se le avisa.
            </>
          )
        }
        confirmLabel="Rechazar"
        variant="danger"
        reason={{ label: 'Motivo del rechazo' }}
        isLoading={reject.isPending}
        error={reject.error}
        onConfirm={(reason) => reject.mutate(reason ?? '')}
        onClose={() => setRejecting(null)}
      />
    </>
  )
}

function ConfirmSettlementModal({ payment, onClose }: { payment: PendingSettlementPayment; onClose: () => void }) {
  const [bankAccountId, setBankAccountId] = useState('')
  const [creditedOn, setCreditedOn] = useState(todayInput())
  const [creditedAmount, setCreditedAmount] = useState(toInput(Math.round(Number(payment.amount))))
  const [bankCharges, setBankCharges] = useState('')
  const [differenceReason, setDifferenceReason] = useState('')
  const [notes, setNotes] = useState('')

  const accounts = useQuery({
    queryKey: ['bank-accounts', { is_active: 1, per_page: 100 }],
    queryFn: () => bankAccountsApi.list({ is_active: 1, per_page: 100 }),
  })

  const mutation = useApiMutation(
    () =>
      paymentSettlementsApi.confirm(
        payment.id,
        settlementConfirmInput({ bankAccountId, creditedOn, creditedAmount, bankCharges, differenceReason, notes }),
      ),
    {
      invalidate: INVALIDATE,
      // Con la política de SEG-04, una diferencia puede quedar pendiente de aprobación (202).
      onSuccess: (outcome) => {
        toast.success(
          outcome.pending
            ? 'La acreditación con diferencia quedó pendiente de aprobación: la debe aprobar otro usuario.'
            : 'Acreditación registrada.',
        )
        onClose()
      },
    },
  )
  const errors = validationErrors(mutation.error)

  // Solo como referencia: la diferencia que se guarda la calcula el backend.
  const credited = toNumber(creditedAmount)
  const difference = credited === null ? null : credited + (toNumber(bankCharges) ?? 0) - Math.round(Number(payment.amount))

  return (
    <FormModal
      title="Confirmar la acreditación"
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
      submitLabel="Confirmar"
      size="lg"
    >
      <p className="text-secondary">
        Cobro de <strong>{formatGuarani(payment.amount)}</strong> por {payment.method.label.toLowerCase()} del{' '}
        {formatDate(payment.payment_date)} · factura {payment.invoice_number}
        {payment.reference && ` · ${payment.reference}`}.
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
            min={payment.payment_date}
            max={todayInput()}
            value={creditedOn}
            onChange={(event) => setCreditedOn(event.target.value)}
            errors={errors}
            hint={`No antes del cobro (${formatDate(payment.payment_date)}).`}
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
            ? 'Solo si lo acreditado más los gastos no coincide con el cobro.'
            : `Diferencia de referencia: ${formatGuarani(difference)}. Es obligatorio y, según la configuración del taller, puede necesitar la aprobación de otro usuario.`
        }
      />
      <TextareaField label="Notas" name="notes" rows={2} maxLength={1000} value={notes} onChange={(event) => setNotes(event.target.value)} errors={errors} />
    </FormModal>
  )
}

function SettlementsTable() {
  const { can } = useAuth()
  const list = useListParams()
  const [status, setStatus] = useState('')
  const [cancelling, setCancelling] = useState<PaymentSettlement | null>(null)

  const params = { ...list.params, status }
  const query = useQuery({
    queryKey: ['payment-settlements', 'list', params],
    queryFn: () => paymentSettlementsApi.list(params),
    placeholderData: keepPreviousData,
  })

  const cancel = useApiMutation((input: CancellationInput) => paymentSettlementsApi.cancel(cancelling!.id, input), {
    invalidate: INVALIDATE,
    successMessage: 'Acreditación anulada: el cobro vuelve a estar pendiente.',
    onSuccess: () => setCancelling(null),
  })

  const columns: Column<PaymentSettlement>[] = [
    {
      key: 'credited',
      header: 'Acreditación',
      render: (settlement) =>
        settlement.bank_account ? (
          <>
            <div>{formatDate(settlement.credited_on)}</div>
            <div className="small text-secondary">{settlement.bank_account.name}</div>
            {settlement.card_settlement && (
              <div className="small text-secondary">
                Liquidación {settlement.card_settlement.document_number} · {settlement.card_settlement.processor_name}
              </div>
            )}
            {settlement.payment_batch && (
              <div className="small">
                <Link to={`/payment-batches/${settlement.payment_batch.id}`}>Lote {settlement.payment_batch.code}</Link>
              </div>
            )}
          </>
        ) : (
          <span className="text-secondary">No llegó</span>
        ),
    },
    {
      key: 'invoice',
      header: 'Factura',
      render: (settlement) => (
        <InvoiceCell invoiceId={settlement.payment.invoice_id} number={settlement.payment.invoice_number} customer={settlement.payment.customer_name} />
      ),
    },
    {
      key: 'payment',
      header: 'Cobro',
      render: (settlement) => (
        <>
          <div className="text-nowrap">{formatGuarani(settlement.payment.amount)}</div>
          <div className="small text-secondary">
            {settlement.payment.method.label} · {formatDate(settlement.payment.payment_date)}
          </div>
        </>
      ),
    },
    {
      key: 'amounts',
      header: 'Acreditado',
      className: 'text-end text-nowrap',
      render: (settlement) =>
        settlement.credited_amount === null ? (
          <span className="text-secondary">—</span>
        ) : (
          <>
            <div>{formatGuarani(settlement.credited_amount)}</div>
            {Number(settlement.bank_charges) > 0 && <div className="small text-secondary">gastos {formatGuarani(settlement.bank_charges)}</div>}
            {Number(settlement.commission_amount) > 0 && (
              <div className="small text-secondary">comisión {formatGuarani(settlement.commission_amount)}</div>
            )}
            {Number(settlement.difference_amount) !== 0 && (
              <div className="small text-warning">diferencia {formatGuarani(settlement.difference_amount)}</div>
            )}
          </>
        ),
    },
    {
      key: 'status',
      header: 'Estado',
      render: (settlement) => (
        <>
          <StatusBadge value={settlement.status.value} map={PAYMENT_SETTLEMENT_STATUS} />
          {settlement.payment_needs_cancel && <span className="badge bg-red-lt ms-1">Cobro a anular</span>}
          <ReconciledBadge reconciliation={settlement.reconciliation} />
          <div className="small text-secondary text-truncate" style={{ maxWidth: '18rem' }}>
            {settlement.status.value === 'cancelled'
              ? cancellationReasonText(settlement.cancellation_reason, settlement.cancellation_reason_code)
              : (settlement.rejection_reason ?? settlement.difference_reason)}
          </div>
        </>
      ),
    },
    ...(can('payment-settlements.cancel')
      ? [
          {
            key: 'actions',
            header: <span className="visually-hidden">Acciones</span>,
            className: 'w-1 text-nowrap',
            render: (settlement: PaymentSettlement) =>
              // Q-3: la línea de una liquidación de tarjeta se anula con toda la liquidación; CON-03: la fila de un
              // cobro de un lote, con la acreditación del lote (desde su detalle).
              (settlement.status.value === 'confirmed' || settlement.status.value === 'rejected') &&
              !settlement.card_settlement &&
              !settlement.payment_batch &&
              // CON-04: conciliada, no se anula hasta desmarcarla o anular la conciliación.
              !settlement.reconciliation && (
                <IconButton label={`Anular la acreditación del cobro de ${formatGuarani(settlement.payment.amount)}`} icon={IconBan} variant="danger" onClick={() => setCancelling(settlement)} />
              ),
          },
        ]
      : []),
  ]

  return (
    <>
      <DataTable
        columns={columns}
        rows={query.data?.items}
        rowKey={(settlement) => settlement.id}
        isLoading={query.isFetching}
        error={query.error}
        onRetry={() => void query.refetch()}
        pagination={query.data?.pagination}
        onPageChange={list.setPage}
        emptyMessage="No hay acreditaciones registradas."
        search={{ value: list.searchInput, onChange: list.setSearchInput, placeholder: 'Factura, recibo, cliente o referencia…' }}
        toolbar={
          <select
            className="form-select form-select-sm w-auto"
            aria-label="Filtrar por estado"
            value={status}
            onChange={(event) => {
              setStatus(event.target.value)
              list.setPage(1)
            }}
          >
            <option value="">Todos los estados</option>
            {Object.entries(PAYMENT_SETTLEMENT_STATUS).map(([value, { label }]) => (
              <option key={value} value={value}>
                {label}
              </option>
            ))}
          </select>
        }
      />
      <div className="small text-secondary mt-2">
        Una acreditación no se edita: el administrador la anula y el cobro vuelve a pendientes para cargarla de nuevo. Un
        rechazo marca el cobro para anular: lo anula el administrador desde la factura.
      </div>
      <ConfirmDialog
        open={cancelling !== null}
        title="Anular la acreditación"
        message={
          cancelling && (
            <>
              ¿Anular la acreditación del cobro de <strong>{formatGuarani(cancelling.payment.amount)}</strong> de la factura{' '}
              {cancelling.payment.invoice_number}? El cobro vuelve a estar pendiente de acreditar.
            </>
          )
        }
        confirmLabel="Anular"
        variant="danger"
        reason={{ withCode: true }}
        isLoading={cancel.isPending}
        error={cancel.error}
        onConfirm={(reason, reasonCode) => cancel.mutate({ reason: reason ?? '', reason_code: reasonCode ?? null })}
        onClose={() => setCancelling(null)}
      />
    </>
  )
}
