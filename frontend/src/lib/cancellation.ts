/**
 * Anulaciones (SEG-03, historial 2.154): motivo en texto, obligatorio, y motivo tipificado opcional. El catálogo es
 * `App\Enums\CancellationReasonCode` del backend, igual para todos los documentos que se anulan.
 */
export type CancellationReasonCode = 'data_entry_error' | 'duplicate' | 'client_request' | 'wrong_data' | 'other'

export const cancellationReasonCodeLabels: Record<CancellationReasonCode, string> = {
  data_entry_error: 'Error de carga',
  duplicate: 'Duplicado',
  client_request: 'Pedido del cliente',
  wrong_data: 'Datos o monto equivocados',
  other: 'Otro',
}

/** Como lo devuelve la API en `cancellation_reason_code`. */
export interface CancellationReasonCodeValue {
  value: CancellationReasonCode
  label: string
}

/** Cuerpo de `POST …/cancel`. */
export interface CancellationInput {
  reason: string
  reason_code: CancellationReasonCode | null
}

/** El motivo para mostrar: «Duplicado · texto», o solo el texto si no se tipificó. */
export function cancellationReasonText(
  reason: string | null | undefined,
  code: CancellationReasonCodeValue | null | undefined,
): string {
  return [code?.label, reason].filter(Boolean).join(' · ')
}
