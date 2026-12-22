import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { IconArrowBackUp, IconBan, IconCash, IconFileInvoice } from '@tabler/icons-react'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'
import { IconButton } from '@/components/ui/IconButton'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { CashSessionPicker } from '@/features/cash-sessions/CashSessionPicker'
import {
  CLIENT_CREDIT_STATE,
  CLIENT_REFUND_STATUS,
  CREDIT_INVALIDATE,
  clientCreditsApi,
  type ClientCreditApplication,
  type ClientCreditDetail,
  type ClientRefund,
} from '@/features/client-credits/api'
import { CreditOrigin } from '@/features/client-credits/ClientCreditsPage'
import { ApplyCreditModal, RefundModal } from '@/features/client-credits/CreditForms'
import { cancellationMessage } from '@/features/operation-approvals/api'
import { PendingApprovalNotice } from '@/features/operation-approvals/PendingApprovalNotice'
import { PAYMENT_STATUS } from '@/features/payments/api'
import { cancellationReasonText, type CancellationInput } from '@/lib/cancellation'
import { formatDate, formatDateTime, formatGuarani } from '@/lib/format'
import { toast } from '@/lib/toast'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

/**
 * Detalle de un saldo a favor (COB-07): su origen, lo aplicado, lo devuelto y lo disponible. Aplicar y devolver es del
 * administrador y del cajero; anular aplicaciones y devoluciones y dar de baja, solo del administrador (SEG-02).
 */
export function ClientCreditDetailPage() {
  const { id } = useParams()
  const creditId = Number(id)
  const query = useQuery({ queryKey: ['client-credits', creditId], queryFn: () => clientCreditsApi.show(creditId) })

  return (
    <>
      <PageHeader pretitle="Saldos a favor" title={query.data ? `Saldo a favor ${query.data.code}` : 'Saldo a favor'} />
      <PageBody>
        {query.data ? (
          <CreditDetail credit={query.data} />
        ) : query.error ? (
          <ErrorState error={query.error} onRetry={() => void query.refetch()} />
        ) : (
          <LoadingState />
        )}
      </PageBody>
    </>
  )
}

function CreditDetail({ credit }: { credit: ClientCreditDetail }) {
  const { can } = useAuth()
  const [applying, setApplying] = useState(false)
  const [refunding, setRefunding] = useState(false)
  const [writingOff, setWritingOff] = useState(false)
  const [cancellingApplication, setCancellingApplication] = useState<ClientCreditApplication | null>(null)
  const [cancellingRefund, setCancellingRefund] = useState<ClientRefund | null>(null)
  const [cashSessionId, setCashSessionId] = useState<number | null>(null)

  const available = credit.state.value === 'available' && !credit.pending_approval

  const writeOff = useApiMutation((reason: string) => clientCreditsApi.writeOff(credit.id, reason), {
    invalidate: CREDIT_INVALIDATE,
    onSuccess: (outcome) => {
      toast.success(outcome.pending ? 'La baja quedó pendiente de aprobación: la debe aprobar otro usuario.' : 'Saldo a favor dado de baja.')
      setWritingOff(false)
    },
  })
  const cancelApplication = useApiMutation((input: CancellationInput) => clientCreditsApi.cancelApplication(cancellingApplication!.id, input), {
    invalidate: CREDIT_INVALIDATE,
    successMessage: 'Aplicación anulada: el importe volvió al saldo a favor y a la factura.',
    onSuccess: () => setCancellingApplication(null),
  })
  const cancelRefund = useApiMutation(
    (input: CancellationInput) => clientCreditsApi.cancelRefund(cancellingRefund!.id, { ...input, cash_session_id: cashSessionId }),
    {
      invalidate: CREDIT_INVALIDATE,
      onSuccess: (outcome) => {
        toast.success(cancellationMessage(outcome, 'Devolución anulada: el importe volvió al saldo a favor.'))
        setCancellingRefund(null)
      },
    },
  )

  return (
    <>
      {credit.pending_approval && <PendingApprovalNotice pending={credit.pending_approval} invalidate={CREDIT_INVALIDATE} />}
      <div className="row row-cards mb-3">
        <div className="col-lg-6">
          <div className="card">
            <div className="card-header">
              <h3 className="card-title">Saldo</h3>
            </div>
            <div className="card-body">
              <dl className="row mb-0">
                <dt className="col-5">Estado</dt>
                <dd className="col-7">
                  <StatusBadge value={credit.state.value} map={CLIENT_CREDIT_STATE} />
                </dd>
                <dt className="col-5">Cliente</dt>
                <dd className="col-7">
                  {credit.client && can('clients.show') ? <Link to={`/clients/${credit.client.id}`}>{credit.client.display_name}</Link> : credit.client?.display_name}
                  {credit.client?.document_number && <div className="small text-secondary">{credit.client.document_number}</div>}
                </dd>
                <dt className="col-5">Origen</dt>
                <dd className="col-7">
                  <CreditOrigin credit={credit} />
                </dd>
                <dt className="col-5">Fecha</dt>
                <dd className="col-7">
                  {formatDate(credit.credit_date)}
                  {credit.age_days !== null && <div className="small text-secondary">hace {credit.age_days} día(s)</div>}
                </dd>
                <dt className="col-5">Registrado</dt>
                <dd className="col-7">
                  {formatDateTime(credit.created_at)}
                  {credit.created_by && <div className="small text-secondary">{credit.created_by.name}</div>}
                </dd>
                {credit.written_off_at && (
                  <>
                    <dt className="col-12 text-warning">Dado de baja el {formatDateTime(credit.written_off_at)}</dt>
                    <dd className="col-12">
                      {credit.written_off_reason}
                      {credit.written_off_by && <div className="small text-secondary">{credit.written_off_by.name}</div>}
                    </dd>
                  </>
                )}
                {credit.cancelled_at && (
                  <>
                    <dt className="col-12 text-red">Anulado el {formatDateTime(credit.cancelled_at)}</dt>
                    <dd className="col-12">
                      {cancellationReasonText(credit.cancellation_reason, credit.cancellation_reason_code)}
                      <div className="small text-secondary">Se anuló con su documento de origen.</div>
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
              <h3 className="card-title">Importes</h3>
            </div>
            <div className="card-body">
              <dl className="row mb-0">
                <dt className="col-6">Importe</dt>
                <dd className="col-6 text-end">{formatGuarani(credit.amount)}</dd>
                <dt className="col-6">Aplicado a facturas</dt>
                <dd className="col-6 text-end">{formatGuarani(credit.applied_total)}</dd>
                <dt className="col-6">Devuelto</dt>
                <dd className="col-6 text-end">{formatGuarani(credit.refunded_total)}</dd>
                {Number(credit.written_off_amount) > 0 && (
                  <>
                    <dt className="col-6">Dado de baja</dt>
                    <dd className="col-6 text-end">{formatGuarani(credit.written_off_amount)}</dd>
                  </>
                )}
                <dt className="col-6 fw-bold">Disponible</dt>
                <dd className="col-6 text-end fw-bold">{formatGuarani(credit.available)}</dd>
              </dl>
              {available && (
                <div className="d-flex flex-wrap gap-2 mt-3">
                  {can('client-credits.apply') && (
                    <button type="button" className="btn btn-primary" onClick={() => setApplying(true)}>
                      <IconFileInvoice size={18} className="me-1" aria-hidden="true" />
                      Aplicar a una factura
                    </button>
                  )}
                  {can('client-credits.refund') && (
                    <button type="button" className="btn btn-outline-primary" onClick={() => setRefunding(true)}>
                      <IconCash size={18} className="me-1" aria-hidden="true" />
                      Devolver dinero
                    </button>
                  )}
                  {can('client-credits.cancel') && (
                    <button type="button" className="btn btn-outline-danger" onClick={() => setWritingOff(true)}>
                      <IconBan size={18} className="me-1" aria-hidden="true" />
                      Dar de baja
                    </button>
                  )}
                </div>
              )}
            </div>
          </div>
        </div>
      </div>

      <div className="card mb-3">
        <div className="card-header">
          <h3 className="card-title">Aplicaciones</h3>
        </div>
        {credit.applications.length === 0 ? (
          <div className="card-body text-secondary">Todavía no se aplicó a ninguna factura.</div>
        ) : (
          <div className="table-responsive">
            <table className="table table-vcenter card-table">
              <thead>
                <tr>
                  <th>Aplicación</th>
                  <th>Factura</th>
                  <th>Estado</th>
                  <th className="text-end">Importe</th>
                  <th className="w-1">
                    <span className="visually-hidden">Acciones</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                {credit.applications.map((application) => (
                  <tr key={application.id}>
                    <td>
                      {application.code}
                      <div className="small text-secondary">
                        {formatDate(application.application_date)}
                        {application.created_by && ` · ${application.created_by.name}`}
                      </div>
                    </td>
                    <td>{can('invoices.show') ? <Link to={`/invoices/${application.invoice_id}`}>{application.invoice_number}</Link> : application.invoice_number}</td>
                    <td>
                      <StatusBadge value={application.status.value} map={PAYMENT_STATUS} />
                      {application.cancelled_at && (
                        <div className="small text-secondary">{cancellationReasonText(application.cancellation_reason, application.cancellation_reason_code)}</div>
                      )}
                    </td>
                    <td className="text-end text-nowrap">{formatGuarani(application.amount)}</td>
                    <td>
                      {application.status.value === 'registered' && can('client-credits.cancel') && (
                        <IconButton label={`Anular la aplicación ${application.code}`} icon={IconBan} variant="danger" onClick={() => setCancellingApplication(application)} />
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      <div className="card mb-3">
        <div className="card-header">
          <h3 className="card-title">Devoluciones</h3>
        </div>
        {credit.refunds.length === 0 ? (
          <div className="card-body text-secondary">Sin devoluciones.</div>
        ) : (
          <div className="table-responsive">
            <table className="table table-vcenter card-table">
              <thead>
                <tr>
                  <th>Devolución</th>
                  <th>Medio</th>
                  <th>Autorizó / ejecutó</th>
                  <th>Estado</th>
                  <th className="text-end">Importe</th>
                  <th className="w-1">
                    <span className="visually-hidden">Acciones</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                {credit.refunds.map((refund) => (
                  <tr key={refund.id}>
                    <td>
                      {refund.code}
                      <div className="small text-secondary">{formatDate(refund.refund_date)}</div>
                      <div className="small text-secondary">{refund.reason}</div>
                    </td>
                    <td>
                      {refund.method.label}
                      <div className="small text-secondary">
                        {refund.method.value === 'cash'
                          ? (refund.cash_session?.cash_register_name ?? '')
                          : [refund.bank_account?.name, refund.reference].filter(Boolean).join(' · ')}
                      </div>
                    </td>
                    <td>
                      {(refund.approved_by ?? refund.created_by)?.name}
                      <div className="small text-secondary">{refund.created_by?.name}</div>
                    </td>
                    <td>
                      <StatusBadge value={refund.status.value} map={CLIENT_REFUND_STATUS} />
                      {refund.rejection_reason && <div className="small text-secondary">{refund.rejection_reason}</div>}
                      {refund.cancelled_at && (
                        <div className="small text-secondary">{cancellationReasonText(refund.cancellation_reason, refund.cancellation_reason_code)}</div>
                      )}
                      {refund.pending_approval && <PendingApprovalNotice pending={refund.pending_approval} invalidate={CREDIT_INVALIDATE} compact />}
                    </td>
                    <td className="text-end text-nowrap">{formatGuarani(refund.amount)}</td>
                    <td className="text-nowrap">
                      <IconButton label={`Descargar la constancia de la devolución ${refund.code}`} icon={IconArrowBackUp} onClick={() => void clientCreditsApi.refundPdf(refund).catch((error: Error) => toast.error(error.message))} />
                      {refund.status.value === 'registered' && can('client-credits.cancel') && (
                        <IconButton label={`Anular la devolución ${refund.code}`} icon={IconBan} variant="danger" onClick={() => setCancellingRefund(refund)} />
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {applying && <ApplyCreditModal credit={credit} onClose={() => setApplying(false)} />}
      {refunding && <RefundModal credit={credit} onClose={() => setRefunding(false)} />}
      <ConfirmDialog
        open={writingOff}
        title="Dar de baja el saldo a favor"
        message={
          <>
            ¿Dar de baja los <strong>{formatGuarani(credit.available)}</strong> disponibles del saldo {credit.code}? El cliente deja
            de tenerlos a favor. Es una decisión administrativa (por ejemplo, de la contadora): indique el motivo.
          </>
        }
        confirmLabel="Dar de baja"
        variant="danger"
        reason={{ label: 'Motivo de la baja' }}
        isLoading={writeOff.isPending}
        error={writeOff.error}
        onConfirm={(reason) => writeOff.mutate(reason ?? '')}
        onClose={() => setWritingOff(false)}
      />
      <ConfirmDialog
        open={cancellingApplication !== null}
        title="Anular la aplicación"
        message={
          cancellingApplication && (
            <>
              ¿Anular la aplicación {cancellingApplication.code} de {formatGuarani(cancellingApplication.amount)} a la factura{' '}
              {cancellingApplication.invoice_number}? El importe vuelve al saldo a favor y la factura recupera ese saldo.
            </>
          )
        }
        confirmLabel="Anular"
        variant="danger"
        reason={{ withCode: true }}
        isLoading={cancelApplication.isPending}
        error={cancelApplication.error}
        onConfirm={(reason, reasonCode) => cancelApplication.mutate({ reason: reason ?? '', reason_code: reasonCode ?? null })}
        onClose={() => setCancellingApplication(null)}
      />
      <ConfirmDialog
        open={cancellingRefund !== null}
        title="Anular la devolución"
        message={
          cancellingRefund && (
            <>
              ¿Anular la devolución {cancellingRefund.code} de {formatGuarani(cancellingRefund.amount)}? El importe vuelve al saldo a
              favor{cancellingRefund.method.value === 'cash' && ' y el efectivo vuelve a la caja'}.
            </>
          )
        }
        confirmLabel="Anular"
        variant="danger"
        reason={{ withCode: true }}
        isLoading={cancelRefund.isPending}
        error={cancelRefund.error}
        onConfirm={(reason, reasonCode) => cancelRefund.mutate({ reason: reason ?? '', reason_code: reasonCode ?? null })}
        onClose={() => setCancellingRefund(null)}
      >
        {cancellingRefund?.method.value === 'cash' && (
          <CashSessionPicker cash value={cashSessionId} onChange={setCashSessionId} errors={validationErrors(cancelRefund.error)} forCancellation />
        )}
      </ConfirmDialog>
    </>
  )
}
