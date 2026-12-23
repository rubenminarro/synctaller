import type { StatusMap } from '@/components/ui/StatusBadge'
import { getData, getPage, getWithMeta, patchData, postData } from '@/services/api'
import type { ListParams, Pagination } from '@/types/api'

export type InternalNotificationType =
  | 'budget_approved'
  | 'budget_rejected'
  | 'work_order_completed'
  | 'part_out_of_stock'
  | 'extra_part_awaiting_approval'
  | 'accounts_payable_overdue'
  | 'invoice_stamp_alert'
  | 'operation_approval_requested'
  | 'operation_approval_decided'
  | 'collection_follow_up'
  | 'payment_settlement_rejected'

/** `UserNotificationResource`: aviso interno de la bandeja del usuario. */
export interface UserNotification {
  id: string
  type: { value: InternalNotificationType; label: string | null }
  title: string | null
  message: string | null
  /** Documento que lo originó (o el cliente, en un seguimiento de cobranza); las cuentas por pagar vencidas no tienen. */
  subject: {
    type: 'budget' | 'work_order' | 'operation_approval' | 'invoice_stamp' | 'client' | 'insurer' | 'invoice' | 'payment_batch'
    id: number
    code: string | null
  } | null
  read_at: string | null
  created_at: string
}

export interface InboxMeta {
  pagination: Pagination
  unread_count: number
}

export const INTERNAL_NOTIFICATION_TYPES: Record<InternalNotificationType, string> = {
  budget_approved: 'Presupuesto aprobado',
  budget_rejected: 'Presupuesto rechazado',
  work_order_completed: 'Orden de trabajo completada',
  part_out_of_stock: 'Repuesto sin stock',
  extra_part_awaiting_approval: 'Repuesto extra pendiente de aprobación',
  accounts_payable_overdue: 'Cuentas por pagar vencidas',
  invoice_stamp_alert: 'Timbrado por vencer o agotarse',
  operation_approval_requested: 'Solicitud pendiente de aprobación',
  operation_approval_decided: 'Solicitud de aprobación decidida',
  collection_follow_up: 'Seguimiento de cobranza',
  payment_settlement_rejected: 'Cobro no acreditado',
}

/** Pantalla del documento que originó el aviso (cuentas por pagar no tiene documento propio). */
export function internalNotificationLink(notification: UserNotification): string | null {
  if (notification.subject?.type === 'budget') return `/budgets/${notification.subject.id}`
  if (notification.subject?.type === 'work_order') return `/work-orders/${notification.subject.id}`
  if (notification.type.value === 'accounts_payable_overdue') return '/accounts-payable'
  // FAC-02: la pantalla de timbrados (no tienen detalle propio).
  if (notification.subject?.type === 'invoice_stamp') return '/invoice-stamps'
  // SEG-04: la bandeja de aprobaciones (las solicitudes no tienen pantalla propia).
  if (notification.subject?.type === 'operation_approval') return '/operation-approvals'
  // COB-06: la ficha del cliente, con sus gestiones de cobranza.
  if (notification.subject?.type === 'client') return `/clients/${notification.subject.id}`
  // ASE-02: la ficha de la aseguradora, con su cuenta y sus gestiones.
  if (notification.subject?.type === 'insurer') return `/insurers/${notification.subject.id}`
  // CON-02a: la factura del cobro que no se acreditó, para anularlo.
  if (notification.subject?.type === 'invoice') return `/invoices/${notification.subject.id}`
  // CON-03: el lote de pago cuya transferencia no llegó, para anularlo.
  if (notification.subject?.type === 'payment_batch') return `/payment-batches/${notification.subject.id}`
  return null
}

export type ClientNotificationType =
  | 'budget_sent'
  | 'vehicle_ready'
  | 'invoice_due_soon'
  | 'invoice_overdue'
  | 'maintenance_due_soon'
  | 'maintenance_overdue'
  // Avisos de cobro a la aseguradora (M11): van a su email de facturación.
  | 'insurer_invoice_due_soon'
  | 'insurer_invoice_overdue'

export type ClientNotificationStatus = 'pending' | 'sent' | 'failed' | 'skipped'

/** Alias del morph map del backend para el documento del aviso. */
export type ClientNotificationSubjectType = 'budget' | 'reception' | 'invoice' | 'vehicle_maintenance'

/** `ClientNotificationResource` (listado). */
export interface ClientNotification {
  id: number
  client_id: number
  client_name?: string
  type: { value: ClientNotificationType; label: string }
  channel: { value: string; label: string }
  subject: { type: ClientNotificationSubjectType; id: number }
  recipient: string | null
  status: { value: ClientNotificationStatus; label: string }
  /** Motivo de `skipped` o error de `failed`. */
  error: string | null
  sent_at: string | null
  resent_from_id: number | null
  created_at: string
}

/** `ShowClientNotificationResource` (detalle y reenvío). */
export interface ClientNotificationDetail extends Omit<ClientNotification, 'client_id' | 'client_name' | 'subject'> {
  client: {
    id: number
    full_name: string
    email: string | null
    phone: string | null
    notifications_enabled: boolean
  } | null
  subject: { type: ClientNotificationSubjectType; id: number; code: string | null }
  attempts: number
  created_by: { id: number; name: string } | null
  updated_at: string
}

export const CLIENT_NOTIFICATION_TYPES: Record<ClientNotificationType, string> = {
  budget_sent: 'Presupuesto enviado',
  vehicle_ready: 'Vehículo listo',
  invoice_due_soon: 'Factura por vencer',
  invoice_overdue: 'Factura vencida',
  maintenance_due_soon: 'Mantenimiento próximo',
  maintenance_overdue: 'Mantenimiento vencido',
  insurer_invoice_due_soon: 'Factura por vencer (aseguradora)',
  insurer_invoice_overdue: 'Factura vencida (aseguradora)',
}

/** Los avisos de cobro a la aseguradora no dependen de la casilla de avisos del cliente (M11). */
export function isInsurerNotification(type: ClientNotificationType): boolean {
  return type === 'insurer_invoice_due_soon' || type === 'insurer_invoice_overdue'
}

export const CLIENT_NOTIFICATION_STATUS: StatusMap = {
  pending: { label: 'Pendiente', color: 'yellow' },
  sent: { label: 'Enviado', color: 'green' },
  failed: { label: 'Fallido', color: 'red' },
  skipped: { label: 'Omitido', color: 'secondary' },
}

/** Pantalla del documento del aviso; el mantenimiento no tiene pantalla propia por id. */
export function clientNotificationLink(subject: { type: ClientNotificationSubjectType; id: number }): string | null {
  switch (subject.type) {
    case 'budget':
      return `/budgets/${subject.id}`
    case 'reception':
      return `/receptions/${subject.id}`
    case 'invoice':
      return `/invoices/${subject.id}`
    default:
      return null
  }
}

export const SUBJECT_LABELS: Record<ClientNotificationSubjectType, string> = {
  budget: 'Presupuesto',
  reception: 'Recepción',
  invoice: 'Factura',
  vehicle_maintenance: 'Mantenimiento',
}

export const notificationsApi = {
  /** Bandeja interna: sin permiso, cada usuario ve solo sus avisos. */
  inbox: (params: ListParams) => getWithMeta<UserNotification[], InboxMeta>('/me/notifications', params),
  markAsRead: (id: string) => patchData<UserNotification>(`/me/notifications/${id}/read`),
  markAllAsRead: () => postData<{ marked_count: number }>('/me/notifications/read-all'),

  clientList: (params: ListParams) => getPage<ClientNotification>('/client-notifications', params),
  forClient: (clientId: number, params: ListParams) => getPage<ClientNotification>(`/clients/${clientId}/notifications`, params),
  clientShow: (id: number) => getData<ClientNotificationDetail>(`/client-notifications/${id}`),
  resend: (id: number) => postData<ClientNotificationDetail>(`/client-notifications/${id}/resend`),
}
