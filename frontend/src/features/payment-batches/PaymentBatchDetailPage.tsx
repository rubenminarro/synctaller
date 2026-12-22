import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { IconBan, IconCheck, IconX } from '@tabler/icons-react'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { CashSessionPicker } from '@/features/cash-sessions/CashSessionPicker'
import { cancellationMessage } from '@/features/operation-approvals/api'
import { PendingApprovalNotice } from '@/features/operation-approvals/PendingApprovalNotice'
import { BATCH_INVALIDATE, PAYMENT_BATCH_STATUS, paymentBatchesApi, type PaymentBatchDetail } from '@/features/payment-batches/api'
import { BatchSettlementModal } from '@/features/payment-batches/BatchSettlementModal'
import { PAYMENT_SETTLEMENT_STATUS } from '@/features/payment-settlements/api'
import { PAYMENT_STATUS } from '@/features/payments/api'
import { ReconciledBadge } from '@/features/reconciliation/ReconciledBadge'
import { cancellationReasonText, type CancellationInput } from '@/lib/cancellation'
import { formatDate, formatDateTime, formatGuarani } from '@/lib/format'
import { toast } from '@/lib/toast'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

/**
 * Detalle de un lote de pago (CON-03): sus cobros, sus retenciones y la acreditación de la transferencia. El lote se
 * anula entero (solo el administrador) y se acredita una vez.
 */
export function PaymentBatchDetailPage() {
  const { id } = useParams()
  const batchId = Number(id)
  const query = useQuery({ queryKey: ['payment-batches', batchId], queryFn: () => paymentBatchesApi.show(batchId) })

  return (
    <>
      <PageHeader pretitle="Lotes de pago" title={query.data ? `Lote ${query.data.code}` : 'Lote de pago'} />
      <PageBody>
        {query.data ? (
          <BatchDetail batch={query.data} />
        ) : query.error ? (
          <ErrorState error={query.error} onRetry={() => void query.refetch()} />
        ) : (
          <LoadingState />
        )}
      </PageBody>
    </>
  )
}

function BatchDetail({ batch }: { batch: PaymentBatchDetail }) {
  const { can } = useAuth()
  const [cancelling, setCancelling] = useState(false)
  const [confirming, setConfirming] = useState(false)
  const [rejecting, setRejecting] = useState(false)
  const [cancellingSettlement, setCancellingSettlement] = useState(false)
  const [cashSessionId, setCashSessionId] = useState<number | null>(null)

  const registered = batch.status.value === 'registered'
  const settlement = batch.settlement_detail
  const settled = settlement !== null && (settlement.status.value === 'confirmed' || settlement.status.value === 'awaiting_approval')

  const cancel = useApiMutation((input: CancellationInput) => paymentBatchesApi.cancel(batch.id, { ...input, cash_session_id: cashSessionId }), {
    invalidate: BATCH_INVALIDATE,
    onSuccess: (outcome) => {
      toast.success(cancellationMessage(outcome, 'Lote anulado: sus cobros y retenciones quedaron anulados.'))
      setCancelling(false)
    },
  })
  const reject = useApiMutation((reason: string) => paymentBatchesApi.rejectSettlement(batch.id, reason), {
    invalidate: BATCH_INVALIDATE,
    successMessage: 'Rechazo registrado. El lote sigue registrado hasta que el administrador lo anule.',
    onSuccess: () => setRejecting(false),
  })
  const cancelSettlement = useApiMutation((input: CancellationInput) => paymentBatchesApi.cancelSettlement(settlement!.id, input), {
    invalidate: BATCH_INVALIDATE,
    successMessage: 'Acreditación del lote anulada: el lote vuelve a estar pendiente.',
    onSuccess: () => setCancellingSettlement(false),
  })

  return (
    <>
      {batch.pending_approval && <PendingApprovalNotice pending={batch.pending_approval} invalidate={BATCH_INVALIDATE} />}
      <div className="row row-cards mb-3">
        <div className="col-lg-6">
          <div className="card">
            <div className="card-header">
              <h3 className="card-title">Transferencia</h3>
              <div className="card-actions">
                {registered && !batch.pending_approval && can('payment-batches.cancel') && (
                  <button type="button" className="btn btn-sm btn-outline-danger" disabled={settled} title={settled ? 'Primero se anula la acreditación del lote.' : undefined} onClick={() => setCancelling(true)}>
                    <IconBan size={16} className="me-1" aria-hidden="true" />
                    Anular lote
                  </button>
                )}
              </div>
            </div>
            <div className="card-body">
              <dl className="row mb-0">
                <dt className="col-5">Estado</dt>
                <dd className="col-7">
                  <StatusBadge value={batch.status.value} map={PAYMENT_BATCH_STATUS} />
                </dd>
                <dt className="col-5">Pagador</dt>
                <dd className="col-7">
                  {batch.client && can('clients.show') ? <Link to={`/clients/${batch.client.id}`}>{batch.client.display_name}</Link> : batch.client?.display_name}
                </dd>
                <dt className="col-5">Medio</dt>
                <dd className="col-7">
                  {batch.method.label} · {batch.reference}
                  {batch.bank && <div className="small text-secondary">{batch.bank}</div>}
                </dd>
                <dt className="col-5">Fecha</dt>
                <dd className="col-7">{formatDate(batch.batch_date)}</dd>
                <dt className="col-5">Importe</dt>
                <dd className="col-7 fw-bold">{formatGuarani(batch.transfer_amount)}</dd>
                {batch.client_credit && (
                  <>
                    <dt className="col-5">Saldo a favor</dt>
                    <dd className="col-7">
                      {can('client-credits.show') ? <Link to={`/client-credits/${batch.client_credit.id}`}>{batch.client_credit.code}</Link> : batch.client_credit.code}{' '}
                      por {formatGuarani(batch.client_credit.amount)}
                      <div className="small text-secondary">El sobrante de la transferencia, disponible {formatGuarani(batch.client_credit.available)}.</div>
                    </dd>
                  </>
                )}
                <dt className="col-5">Registrado</dt>
                <dd className="col-7">
                  {formatDateTime(batch.created_at)}
                  {batch.created_by && <div className="small text-secondary">{batch.created_by.name}</div>}
                </dd>
                {batch.notes && (
                  <>
                    <dt className="col-5">Notas</dt>
                    <dd className="col-7">{batch.notes}</dd>
                  </>
                )}
                {batch.status.value === 'cancelled' && (
                  <>
                    <dt className="col-12 text-red">Anulado el {formatDateTime(batch.cancelled_at)}</dt>
                    <dd className="col-12">
                      {cancellationReasonText(batch.cancellation_reason, batch.cancellation_reason_code)}
                      {batch.cancelled_by && <div className="small text-secondary">{batch.cancelled_by.name}</div>}
                    </dd>
                  </>
                )}
              </dl>
            </div>
          </div>
        </div>
        <div className="col-lg-6">
          <div className="card">
            <div className="card-header">
              <h3 className="card-title">Acreditación</h3>
              <div className="card-actions">
                {registered && settlement === null && can('payment-settlements.confirm') && (
                  <button type="button" className="btn btn-sm btn-outline-primary me-1" onClick={() => setConfirming(true)}>
                    <IconCheck size={16} className="me-1" aria-hidden="true" />
                    Confirmar
                  </button>
                )}
                {registered && settlement === null && can('payment-settlements.reject') && (
                  <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setRejecting(true)}>
                    <IconX size={16} className="me-1" aria-hidden="true" />
                    Rechazar
                  </button>
                )}
                {registered && settlement && (settlement.status.value === 'confirmed' || settlement.status.value === 'rejected') && !settlement.reconciliation && can('payment-settlements.cancel') && (
                  <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setCancellingSettlement(true)}>
                    <IconBan size={16} className="me-1" aria-hidden="true" />
                    Anular acreditación
                  </button>
                )}
              </div>
            </div>
            <div className="card-body">
              {settlement === null ? (
                <div className="text-secondary">
                  {registered ? 'Pendiente: la transferencia todavía no figura acreditada en una cuenta del taller.' : 'Sin acreditación.'}
                </div>
              ) : (
                <dl className="row mb-0">
                  <dt className="col-5">Estado</dt>
                  <dd className="col-7">
                    <StatusBadge value={settlement.status.value} map={PAYMENT_SETTLEMENT_STATUS} />
                    {settlement.batch_needs_cancel && <span className="badge bg-red-lt ms-1">Lote a anular</span>}
                    <ReconciledBadge reconciliation={settlement.reconciliation} />
                  </dd>
                  {settlement.bank_account && (
                    <>
                      <dt className="col-5">Cuenta</dt>
                      <dd className="col-7">{settlement.bank_account.name}</dd>
                      <dt className="col-5">Fecha</dt>
                      <dd className="col-7">{formatDate(settlement.credited_on)}</dd>
                      <dt className="col-5">Acreditado</dt>
                      <dd className="col-7">
                        {formatGuarani(settlement.credited_amount)}
                        {Number(settlement.bank_charges) > 0 && <div className="small text-secondary">gastos {formatGuarani(settlement.bank_charges)}</div>}
                        {Number(settlement.difference_amount) !== 0 && (
                          <div className="small text-warning">
                            diferencia {formatGuarani(settlement.difference_amount)}: {settlement.difference_reason}
                          </div>
                        )}
                      </dd>
                    </>
                  )}
                  {settlement.rejection_reason && (
                    <>
                      <dt className="col-5">No llegó</dt>
                      <dd className="col-7">{settlement.rejection_reason}</dd>
                    </>
                  )}
                </dl>
              )}
              {settlement?.pending_approval && (
                <PendingApprovalNotice pending={settlement.pending_approval} invalidate={BATCH_INVALIDATE} compact />
              )}
            </div>
          </div>
        </div>
      </div>

      <div className="card mb-3">
        <div className="card-header">
          <h3 className="card-title">Cobros</h3>
        </div>
        <div className="table-responsive">
          <table className="table table-vcenter card-table">
            <thead>
              <tr>
                <th>Factura</th>
                <th>Recibo</th>
                <th>Caja</th>
                <th>Estado</th>
                <th className="text-end">Importe</th>
              </tr>
            </thead>
            <tbody>
              {batch.payments.map((payment) => (
                <tr key={payment.id}>
                  <td>{can('invoices.show') ? <Link to={`/invoices/${payment.invoice_id}`}>{payment.invoice_number}</Link> : payment.invoice_number}</td>
                  <td>{payment.receipt_number ?? <span className="text-secondary">—</span>}</td>
                  <td>{payment.cash_session?.cash_register_name ?? <span className="text-secondary">Fuera de caja</span>}</td>
                  <td>
                    <StatusBadge value={payment.status.value} map={PAYMENT_STATUS} />
                  </td>
                  <td className="text-end text-nowrap">{formatGuarani(payment.amount)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {batch.withholdings.length > 0 && (
        <div className="card mb-3">
          <div className="card-header">
            <h3 className="card-title">Retenciones</h3>
          </div>
          <div className="table-responsive">
            <table className="table table-vcenter card-table">
              <thead>
                <tr>
                  <th>Factura</th>
                  <th>Impuesto</th>
                  <th>Comprobante</th>
                  <th>Fecha</th>
                  <th>Estado</th>
                  <th className="text-end">Importe</th>
                </tr>
              </thead>
              <tbody>
                {batch.withholdings.map((withholding) => (
                  <tr key={withholding.id}>
                    <td>{withholding.invoice_number}</td>
                    <td>{withholding.tax.label}</td>
                    <td>
                      {withholding.certificate_number}
                      <div className="small text-secondary">timbrado {withholding.certificate_stamp_number}</div>
                    </td>
                    <td>{formatDate(withholding.withholding_date)}</td>
                    <td>{withholding.status.label}</td>
                    <td className="text-end text-nowrap">{formatGuarani(withholding.amount)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {confirming && <BatchSettlementModal batch={batch} onClose={() => setConfirming(false)} />}
      <ConfirmDialog
        open={cancelling}
        title="Anular el lote"
        message={
          <>
            ¿Anular el lote <strong>{batch.code}</strong>? Se anulan juntos sus {batch.payments.length} cobros y sus retenciones,
            y las facturas recuperan su saldo. Un lote mal cargado se anula y se carga de nuevo.
          </>
        }
        confirmLabel="Anular lote"
        variant="danger"
        reason={{ withCode: true }}
        isLoading={cancel.isPending}
        error={cancel.error}
        onConfirm={(reason, reasonCode) => cancel.mutate({ reason: reason ?? '', reason_code: reasonCode ?? null })}
        onClose={() => setCancelling(false)}
      >
        <CashSessionPicker cash={false} value={cashSessionId} onChange={setCashSessionId} errors={validationErrors(cancel.error)} forCancellation />
      </ConfirmDialog>
      <ConfirmDialog
        open={rejecting}
        title="Rechazar la acreditación del lote"
        message={
          <>
            La transferencia de <strong>{formatGuarani(batch.transfer_amount)}</strong> no llegó. El lote sigue registrado hasta
            que el administrador lo anule; se le avisa.
          </>
        }
        confirmLabel="Rechazar"
        variant="danger"
        reason={{ label: 'Motivo del rechazo' }}
        isLoading={reject.isPending}
        error={reject.error}
        onConfirm={(reason) => reject.mutate(reason ?? '')}
        onClose={() => setRejecting(false)}
      />
      <ConfirmDialog
        open={cancellingSettlement}
        title="Anular la acreditación del lote"
        message={<>¿Anular la acreditación del lote {batch.code}? El lote vuelve a estar pendiente de acreditar.</>}
        confirmLabel="Anular"
        variant="danger"
        reason={{ withCode: true }}
        isLoading={cancelSettlement.isPending}
        error={cancelSettlement.error}
        onConfirm={(reason, reasonCode) => cancelSettlement.mutate({ reason: reason ?? '', reason_code: reasonCode ?? null })}
        onClose={() => setCancellingSettlement(false)}
      />
    </>
  )
}
