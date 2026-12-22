import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { IconArrowLeft, IconBan, IconCash, IconFileCheck, IconPencil, IconTrash } from '@tabler/icons-react'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { DeleteDialog } from '@/components/ui/DeleteDialog'
import { DownloadButton } from '@/components/ui/DownloadButton'
import { IconButton } from '@/components/ui/IconButton'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { CUSTOMER_CONTACT_FIELDS, INVOICE_PAYMENT_STATUS, INVOICE_STATUS, invoicesApi, type Invoice, type InvoiceItem } from '@/features/invoices/api'
import { CreditNotesCard } from '@/features/invoices/CreditNotes'
import { InvoiceHistoryCard } from '@/features/invoices/InvoiceHistory'
import { cancellationMessage } from '@/features/operation-approvals/api'
import { PendingApprovalNotice } from '@/features/operation-approvals/PendingApprovalNotice'
import { WithholdingsCard } from '@/features/invoices/Withholdings'
import { InvoiceCreditsCard } from '@/features/client-credits/InvoiceCreditsCard'
import { EditInvoiceModal, InvoiceItemModal, IssueInvoiceModal } from '@/features/invoices/InvoiceModals'
import { PAYMENT_STATUS, type Payment } from '@/features/payments/api'
import { SettlementBadge } from '@/features/payment-settlements/SettlementBadge'
import { PaymentDetailModal } from '@/features/payments/PaymentDetailModal'
import { PaymentFormModal } from '@/features/payments/PaymentFormModal'
import { formatDate, formatDateTime, formatGuarani, formatQuantity } from '@/lib/format'
import { toast } from '@/lib/toast'
import { useApiMutation } from '@/lib/useApiMutation'
import { cancellationReasonText, type CancellationInput } from '@/lib/cancellation'

export function InvoiceDetailPage() {
  const { id } = useParams()
  const invoiceId = Number(id)

  const query = useQuery({
    queryKey: ['invoices', 'detail', invoiceId],
    queryFn: () => invoicesApi.show(invoiceId),
    enabled: Number.isInteger(invoiceId),
  })

  if (!query.data) {
    return (
      <>
        <PageHeader pretitle="Facturas" title="Factura" />
        <PageBody>
          <div className="card">
            {query.error ? <ErrorState error={query.error} onRetry={() => void query.refetch()} /> : <LoadingState />}
          </div>
        </PageBody>
      </>
    )
  }

  return <InvoiceDetail invoice={query.data} />
}

/**
 * Factura `draft → issued → cancelled`. Solo el borrador se edita; emitida, solo se anula (sin pagos vigentes) dentro
 * del mes de emisión (V19, `is_cancellable`); después se corrige con una nota de crédito.
 */
function InvoiceDetail({ invoice }: { invoice: Invoice }) {
  const { can } = useAuth()
  const navigate = useNavigate()
  const [dialog, setDialog] = useState<'edit' | 'issue' | 'cancel' | 'delete' | 'pay' | null>(null)
  const status = invoice.status.value
  const draft = status === 'draft'
  const issued = status === 'issued'

  const cancel = useApiMutation((input: CancellationInput) => invoicesApi.cancel(invoice.id, input), {
    // La OT queda sin factura vigente: se puede volver a facturar.
    invalidate: [['invoices'], ['work-orders'], ['operation-approvals']],
    // Con la política de SEG-04 puede quedar pendiente de aprobación (202).
    onSuccess: (outcome) => {
      toast.success(cancellationMessage(outcome, 'Factura anulada.'))
      setDialog(null)
    },
  })

  return (
    <>
      <PageHeader
        pretitle={`${invoice.kind.value === 'advance' ? invoice.kind.label : 'Factura'} · ${invoice.condition.label}`}
        title={`${invoice.number ?? `Borrador #${invoice.id}`} · ${invoice.customer.name}`}
        actions={
          <>
            {can('work-orders.show') ? (
              <Link to={`/work-orders/${invoice.work_order_id}`} className="btn btn-link">
                <IconArrowLeft size={18} className="me-1" aria-hidden="true" />
                {invoice.work_order_code ?? 'Orden de trabajo'}
              </Link>
            ) : (
              <Link to="/invoices" className="btn btn-link">
                <IconArrowLeft size={18} className="me-1" aria-hidden="true" />
                Facturas
              </Link>
            )}
            <DownloadButton label="PDF" onDownload={() => invoicesApi.pdf(invoice)} />
            {draft && can('invoices.update') && (
              <button type="button" className="btn btn-outline-primary" onClick={() => setDialog('edit')}>
                <IconPencil size={18} className="me-1" aria-hidden="true" />
                Editar datos
              </button>
            )}
            {draft && can('invoices.issue') && (
              <button type="button" className="btn btn-outline-success" onClick={() => setDialog('issue')}>
                <IconFileCheck size={18} className="me-1" aria-hidden="true" />
                Emitir
              </button>
            )}
            {invoice.is_cancellable && !invoice.pending_approval && !invoice.deducted_in && can('invoices.cancel') && (
              <button type="button" className="btn btn-outline-danger" onClick={() => setDialog('cancel')}>
                <IconBan size={18} className="me-1" aria-hidden="true" />
                Anular
              </button>
            )}
            {draft && can('invoices.destroy') && (
              <button type="button" className="btn btn-outline-danger" onClick={() => setDialog('delete')}>
                <IconTrash size={18} className="me-1" aria-hidden="true" />
                Eliminar
              </button>
            )}
          </>
        }
      />
      <PageBody>
        {draft && <MissingCustomerDataAlert invoice={invoice} />}
        <AdvanceNotice invoice={invoice} />
        {invoice.pending_approval && <PendingApprovalNotice pending={invoice.pending_approval} invalidate={[['invoices']]} />}
        {invoice.issuer_snapshot_available === false && (
          <div className="alert alert-info" role="status">
            Esta factura es anterior a la copia de los datos del emisor: su PDF muestra los datos actuales del taller, con
            una leyenda que lo aclara.
          </div>
        )}
        {issued && !invoice.is_cancellable && can('invoices.cancel') && (
          <div className="alert alert-info" role="status">
            Emitida en un mes anterior: ya no se puede anular. Para corregirla, registrar una nota de crédito.
          </div>
        )}
        <div className="row row-cards">
          <div className="col-12 col-lg-4">
            <InvoiceDataCard invoice={invoice} />
            <TotalsCard invoice={invoice} />
            {issued && (
              <div className="card mt-3">
                <div className="card-header">
                  <h3 className="card-title">Cobro</h3>
                  <div className="card-actions">
                    <StatusBadge value={invoice.payment_summary.status} map={INVOICE_PAYMENT_STATUS} />
                  </div>
                </div>
                <div className="card-body">
                  <dl className="row mb-0">
                    <dt className="col-6 fw-normal">Pagado</dt>
                    <dd className="col-6 text-end">{formatGuarani(invoice.payment_summary.paid_total)}</dd>
                    {Number(invoice.payment_summary.credited_total) > 0 && (
                      <>
                        <dt className="col-6 fw-normal">Acreditado (notas de crédito)</dt>
                        <dd className="col-6 text-end">{formatGuarani(invoice.payment_summary.credited_total)}</dd>
                      </>
                    )}
                    {Number(invoice.payment_summary.withheld_total) > 0 && (
                      <>
                        <dt className="col-6 fw-normal">Retenido (IVA y renta)</dt>
                        <dd className="col-6 text-end">{formatGuarani(invoice.payment_summary.withheld_total)}</dd>
                      </>
                    )}
                    {Number(invoice.payment_summary.applied_credit_total ?? 0) > 0 && (
                      <>
                        <dt className="col-6 fw-normal">Saldos a favor aplicados</dt>
                        <dd className="col-6 text-end">{formatGuarani(invoice.payment_summary.applied_credit_total)}</dd>
                      </>
                    )}
                    {Number(invoice.payment_summary.generated_credit_total ?? 0) > 0 && (
                      <>
                        <dt className="col-6 fw-normal">Pasado a saldo a favor</dt>
                        <dd className="col-6 text-end">+ {formatGuarani(invoice.payment_summary.generated_credit_total)}</dd>
                      </>
                    )}
                    <dt className="col-6 h3 mb-0">Saldo</dt>
                    <dd className="col-6 text-end h3 mb-0">{formatGuarani(invoice.payment_summary.balance)}</dd>
                  </dl>
                  {invoice.payment_summary.status !== 'paid' && invoice.payment_summary.status !== 'credited' && can('payments.store') && (
                    <button type="button" className="btn btn-primary w-100 mt-3" onClick={() => setDialog('pay')}>
                      <IconCash size={18} className="me-1" aria-hidden="true" />
                      Registrar pago
                    </button>
                  )}
                </div>
              </div>
            )}
          </div>
          <div className="col-12 col-lg-8">
            <InvoiceItemsTable invoice={invoice} />
            {(invoice.payments?.length ?? 0) > 0 && (
              <div className="mt-3">
                <InvoicePaymentsTable payments={invoice.payments ?? []} />
              </div>
            )}
            <CreditNotesCard invoice={invoice} />
            <WithholdingsCard invoice={invoice} />
            <InvoiceCreditsCard invoice={invoice} />
            <InvoiceHistoryCard invoice={invoice} />
          </div>
        </div>
      </PageBody>

      {dialog === 'edit' && <EditInvoiceModal invoice={invoice} onClose={() => setDialog(null)} />}
      {dialog === 'issue' && <IssueInvoiceModal invoice={invoice} onClose={() => setDialog(null)} />}
      {dialog === 'pay' && <PaymentFormModal invoice={invoice} onClose={() => setDialog(null)} />}
      <ConfirmDialog
        open={dialog === 'cancel'}
        title="Anular factura"
        message={
          <>
            ¿Anular la factura <strong>{invoice.number}</strong>? Es definitivo y su número no se reutiliza. Si tiene pagos
            vigentes, primero hay que anularlos. La orden de trabajo se podrá volver a facturar.
          </>
        }
        confirmLabel="Anular factura"
        variant="danger"
        reason={{ label: 'Motivo de la anulación', withCode: true }}
        isLoading={cancel.isPending}
        error={cancel.error}
        onConfirm={(reason, reasonCode) => cancel.mutate({ reason: reason ?? '', reason_code: reasonCode ?? null })}
        onClose={() => setDialog(null)}
      />
      {dialog === 'delete' && (
        <DeleteDialog
          title="Eliminar borrador"
          message="¿Eliminar el borrador de la factura? La orden de trabajo se podrá volver a facturar."
          onDelete={() => invoicesApi.remove(invoice.id)}
          invalidate={[['invoices'], ['work-orders']]}
          successMessage="Borrador eliminado."
          onClose={() => setDialog(null)}
          onDeleted={() => navigate(can('work-orders.show') ? `/work-orders/${invoice.work_order_id}` : '/invoices', { replace: true })}
        />
      )}
    </>
  )
}

/** V10: la factura debe llevar todos los datos del cliente, pero los de contacto no bloquean la emisión. */
function MissingCustomerDataAlert({ invoice }: { invoice: Invoice }) {
  const missing = invoice.customer.missing
  if (missing.length === 0) return null

  const fields = missing.map((field) => CUSTOMER_CONTACT_FIELDS[field])
  const list = fields.length > 1 ? `${fields.slice(0, -1).join(', ')} y ${fields[fields.length - 1]}` : fields[0]

  return (
    <div className="alert alert-warning" role="alert">
      Faltan datos del cliente en la factura: <strong>{list}</strong>. Se puede emitir igual, pero conviene completarlos
      con «Editar datos».
    </div>
  )
}

/**
 * COB-08 (reglas 6.54): una factura de anticipo descontada en la factura final ya no admite notas de crédito ni
 * anulación; una en borrador frena la factura final de su cliente.
 */
function AdvanceNotice({ invoice }: { invoice: Invoice }) {
  if (invoice.kind.value !== 'advance') return null

  if (invoice.deducted_in) {
    return (
      <div className="alert alert-info" role="status">
        Factura de anticipo descontada en la factura{' '}
        <Link to={`/invoices/${invoice.deducted_in.id}`}>{invoice.deducted_in.number ?? `en borrador #${invoice.deducted_in.id}`}</Link>. Mientras esa
        factura esté vigente, el anticipo no admite notas de crédito ni anulación.
      </div>
    )
  }

  if (invoice.status.value === 'cancelled') return null

  return (
    <div className="alert alert-info" role="status">
      {invoice.status.value === 'draft'
        ? 'Factura de anticipo en borrador: mientras no se emita o se elimine, no se puede generar la factura final de este cliente.'
        : 'Factura de anticipo: se descuenta en la factura final de la OT de este mismo cliente.'}
    </div>
  )
}

function InvoiceDataCard({ invoice }: { invoice: Invoice }) {
  const { can } = useAuth()

  return (
    <div className="card">
      <div className="card-header">
        <h3 className="card-title">{invoice.kind.label}</h3>
        <div className="card-actions">
          <StatusBadge value={invoice.status.value} map={INVOICE_STATUS} />
        </div>
      </div>
      <div className="card-body">
        <dl className="row mb-0">
          <dt className="col-5">Número</dt>
          <dd className="col-7">{invoice.number ?? <span className="text-secondary">Se asigna al emitir</span>}</dd>
          {invoice.stamp.stamp_number && (
            <>
              <dt className="col-5">Timbrado</dt>
              <dd className="col-7">
                {invoice.stamp.stamp_number}
                <div className="small text-secondary">Vence el {formatDate(invoice.stamp.valid_until)}</div>
              </dd>
            </>
          )}
          <dt className="col-5">Emisión</dt>
          <dd className="col-7">{formatDate(invoice.issue_date)}</dd>
          <dt className="col-5">Condición</dt>
          <dd className="col-7">{invoice.condition.label}</dd>
          {invoice.condition.value === 'credit' && (
            <>
              <dt className="col-5">Vencimiento</dt>
              <dd className="col-7">{formatDate(invoice.due_date)}</dd>
            </>
          )}
          <dt className="col-5">Cliente</dt>
          <dd className="col-7">
            {can('clients.show') ? <Link to={`/clients/${invoice.client_id}`}>{invoice.customer.name}</Link> : invoice.customer.name}
          </dd>
          <dt className="col-5">RUC / CI</dt>
          <dd className="col-7">{invoice.customer.tax_id ?? <span className="text-warning">Sin informar</span>}</dd>
          <dt className="col-5">Dirección</dt>
          <dd className="col-7">{invoice.customer.address ?? '—'}</dd>
          <dt className="col-5">Teléfono</dt>
          <dd className="col-7">{invoice.customer.phone ?? '—'}</dd>
          <dt className="col-5">Correo</dt>
          <dd className="col-7 text-break">{invoice.customer.email ?? '—'}</dd>
          <dt className="col-5">Orden de trabajo</dt>
          <dd className="col-7">
            {can('work-orders.show') ? (
              <Link to={`/work-orders/${invoice.work_order_id}`}>{invoice.work_order_code ?? `#${invoice.work_order_id}`}</Link>
            ) : (
              (invoice.work_order_code ?? `#${invoice.work_order_id}`)
            )}
          </dd>
          {invoice.status.value === 'cancelled' && (
            <>
              <dt className="col-12 text-red">Anulada el {formatDateTime(invoice.cancelled_at)}</dt>
              <dd className="col-12 mb-0" style={{ whiteSpace: 'pre-line' }}>
                {cancellationReasonText(invoice.cancellation_reason, invoice.cancellation_reason_code)}
              </dd>
            </>
          )}
        </dl>
      </div>
    </div>
  )
}

/** Totales por tasa e IVA liquidado (IVA incluido en los precios), calculados por el backend. */
function TotalsCard({ invoice }: { invoice: Invoice }) {
  const totals = invoice.totals
  const rows: [string, string][] = [
    ['Exentas', totals.exempt],
    ['Gravadas 5%', totals.taxed_5],
    ['Gravadas 10%', totals.taxed_10],
    ['IVA 5%', totals.iva_5],
    ['IVA 10%', totals.iva_10],
  ]

  return (
    <div className="card mt-3">
      <div className="card-body">
        <dl className="row mb-0">
          {rows.map(([label, value]) => (
            <div key={label} className="col-12 d-flex justify-content-between">
              <span>{label}</span>
              <span>{formatGuarani(value)}</span>
            </div>
          ))}
          {Number(totals.discount) > 0 && (
            <div className="col-12 d-flex justify-content-between text-secondary">
              <span>Descuentos aplicados</span>
              <span>{formatGuarani(totals.discount)}</span>
            </div>
          )}
          <dt className="col-6 h3 mb-0 mt-2">Total</dt>
          <dd className="col-6 text-end h3 mb-0 mt-2">{formatGuarani(totals.total)}</dd>
          <dd className="col-12 small text-secondary mb-0">IVA incluido · total IVA {formatGuarani(totals.iva_total)}</dd>
        </dl>
      </div>
    </div>
  )
}

function InvoiceItemsTable({ invoice }: { invoice: Invoice }) {
  const { can } = useAuth()
  const [editing, setEditing] = useState<InvoiceItem | null>(null)
  const editable = invoice.status.value === 'draft' && can('invoices.update')

  const columns: Column<InvoiceItem>[] = [
    {
      key: 'description',
      header: 'Descripción',
      render: (item) =>
        item.advance_invoice ? (
          <>
            <div>{item.description}</div>
            <div className="small">
              <Link to={`/invoices/${item.advance_invoice.id}`}>Ver la factura de anticipo</Link>
            </div>
          </>
        ) : (
          item.description
        ),
    },
    { key: 'quantity', header: 'Cant.', className: 'text-end', render: (item) => formatQuantity(item.quantity) },
    { key: 'price', header: 'Precio unit.', className: 'text-end text-nowrap', render: (item) => formatGuarani(item.unit_price) },
    { key: 'tax', header: 'IVA', className: 'text-nowrap', render: (item) => item.tax_rate.label },
    {
      key: 'discount',
      header: 'Desc.',
      className: 'text-end text-nowrap',
      render: (item) => (Number(item.discount) > 0 ? formatGuarani(item.discount) : '—'),
    },
    { key: 'total', header: 'Total', className: 'text-end text-nowrap', render: (item) => formatGuarani(item.total) },
    ...(editable
      ? [
          {
            key: 'actions',
            header: <span className="visually-hidden">Acciones</span>,
            className: 'w-1 text-nowrap',
            // La línea que descuenta un anticipo no se edita (ADVANCE_LINE_NOT_EDITABLE).
            render: (item: InvoiceItem) =>
              item.advance_invoice ? null : <IconButton label={`Editar ${item.description}`} icon={IconPencil} onClick={() => setEditing(item)} />,
          },
        ]
      : []),
  ]

  return (
    <>
      <DataTable
        title="Detalle (precios con IVA incluido)"
        columns={columns}
        rows={invoice.items ?? []}
        rowKey={(item) => item.id}
        emptyMessage="La factura no tiene líneas."
      />
      {invoice.status.value === 'draft' && (
        <div className="small text-secondary mt-2">
          {invoice.kind.value === 'advance'
            ? 'En el borrador del anticipo se puede ajustar la descripción, la tasa de IVA (el importe con IVA se mantiene) y el descuento.'
            : 'Las líneas salen de lo usado en la OT. En el borrador se puede ajustar la descripción, la tasa de IVA y el descuento. Las líneas de anticipo no se editan.'}
        </div>
      )}
      {editing && <InvoiceItemModal invoice={invoice} item={editing} onClose={() => setEditing(null)} />}
    </>
  )
}

function InvoicePaymentsTable({ payments }: { payments: Payment[] }) {
  const { can } = useAuth()
  const [selected, setSelected] = useState<Payment | null>(null)

  const columns: Column<Payment>[] = [
    { key: 'date', header: 'Fecha', className: 'text-nowrap', render: (payment) => formatDate(payment.payment_date) },
    {
      key: 'method',
      header: 'Medio',
      render: (payment) => (
        <>
          <div>{payment.method.label}</div>
          <div className="small text-secondary">{[payment.reference, payment.receipt_number].filter(Boolean).join(' · ')}</div>
          {payment.payment_batch && <div className="small text-secondary">Lote {payment.payment_batch.code}</div>}
        </>
      ),
    },
    {
      key: 'amount',
      header: 'Monto',
      className: 'text-end text-nowrap',
      render: (payment) => (
        <>
          <div>{formatGuarani(payment.amount)}</div>
          {Number(payment.change_amount ?? 0) > 0 && <div className="small text-secondary">vuelto {formatGuarani(payment.change_amount)}</div>}
        </>
      ),
    },
    { key: 'status', header: 'Estado', render: (payment) => <StatusBadge value={payment.status.value} map={PAYMENT_STATUS} /> },
    // CON-02a: si el dinero de una transferencia o un cheque llegó a una cuenta del taller.
    { key: 'settlement', header: 'Acreditación', render: (payment) => <SettlementBadge payment={payment} /> },
  ]

  return (
    <>
      <DataTable
        title="Pagos"
        columns={columns}
        rows={payments}
        rowKey={(payment) => payment.id}
        onRowClick={can('payments.show') ? setSelected : undefined}
      />
      {selected && <PaymentDetailModal paymentId={selected.id} onClose={() => setSelected(null)} />}
    </>
  )
}
