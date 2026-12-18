import { StatusBadge } from '@/components/ui/StatusBadge'
import { PAYMENT_SETTLEMENT_STATUS } from '@/features/payment-settlements/api'
import type { Payment } from '@/features/payments/api'
import { formatDate } from '@/lib/format'

/**
 * Estado de acreditación de un cobro (CON-02a): acreditado (con fecha y cuenta), rechazado, en aprobación o pendiente.
 * El efectivo no se acredita (va a la caja) y un cobro anulado ya no espera acreditación.
 */
export function SettlementBadge({ payment }: { payment: Pick<Payment, 'method' | 'status' | 'settlement'> }) {
  if (payment.method.value === 'cash') return <span className="text-secondary">—</span>

  const settlement = payment.settlement
  if (!settlement) {
    return payment.status.value === 'registered' ? (
      <span className="badge bg-azure-lt">Pendiente</span>
    ) : (
      <span className="text-secondary">—</span>
    )
  }

  return (
    <>
      <StatusBadge value={settlement.status.value} map={PAYMENT_SETTLEMENT_STATUS} />
      {settlement.credited_on && (
        <div className="small text-secondary">
          {formatDate(settlement.credited_on)}
          {settlement.bank_account_name && ` · ${settlement.bank_account_name}`}
        </div>
      )}
    </>
  )
}
