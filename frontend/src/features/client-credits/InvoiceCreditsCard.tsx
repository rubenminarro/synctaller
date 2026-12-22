import { Link } from 'react-router-dom'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { CLIENT_CREDIT_STATE } from '@/features/client-credits/api'
import type { Invoice } from '@/features/invoices/api'
import { PAYMENT_STATUS } from '@/features/payments/api'
import { formatDate, formatGuarani } from '@/lib/format'

/**
 * Saldos a favor de una factura (COB-07 y COB-09): los aplicados a ella y los que nacieron de sus notas de crédito. Se
 * gestionan desde el detalle de cada saldo. Sin ninguno, la tarjeta no se muestra.
 */
export function InvoiceCreditsCard({ invoice }: { invoice: Pick<Invoice, 'credit_applications' | 'generated_credits'> }) {
  const { can } = useAuth()
  const applications = invoice.credit_applications ?? []
  const generated = invoice.generated_credits ?? []

  if (applications.length === 0 && generated.length === 0) return null

  const creditLink = (id: number, code: string | null) =>
    can('client-credits.show') ? <Link to={`/client-credits/${id}`}>{code}</Link> : code

  return (
    <div className="card mt-3">
      <div className="card-header">
        <h3 className="card-title">Saldos a favor</h3>
      </div>
      <div className="table-responsive">
        <table className="table table-vcenter card-table">
          <thead>
            <tr>
              <th>Movimiento</th>
              <th>Saldo a favor</th>
              <th>Estado</th>
              <th className="text-end">Importe</th>
            </tr>
          </thead>
          <tbody>
            {generated.map((credit) => (
              <tr key={`credit-${credit.id}`}>
                <td>
                  Excedente de la nota de crédito {credit.origin_document?.number}
                  <div className="small text-secondary">{formatDate(credit.credit_date)} · pasó a saldo a favor del cliente</div>
                </td>
                <td>{creditLink(credit.id, credit.code)}</td>
                <td>
                  <StatusBadge value={credit.state.value} map={CLIENT_CREDIT_STATE} />
                </td>
                <td className="text-end text-nowrap">{formatGuarani(credit.amount)}</td>
              </tr>
            ))}
            {applications.map((application) => (
              <tr key={`application-${application.id}`}>
                <td>
                  Aplicación {application.code}
                  <div className="small text-secondary">{formatDate(application.application_date)}</div>
                </td>
                <td>{creditLink(application.client_credit.id, application.client_credit.code)}</td>
                <td>
                  <StatusBadge value={application.status.value} map={PAYMENT_STATUS} />
                </td>
                <td className="text-end text-nowrap">{formatGuarani(application.amount)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  )
}
