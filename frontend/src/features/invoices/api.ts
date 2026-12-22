import type { ClientCredit, ClientCreditApplication, ClientCreditBrief } from '@/features/client-credits/api'
import type { PaymentBatchRef } from '@/features/payment-batches/api'
import type { StatusMap } from '@/components/ui/StatusBadge'
import type { Payment } from '@/features/payments/api'
import { postCancellation, type CancellationOutcome, type PendingApproval } from '@/features/operation-approvals/api'
import { deleteData, downloadFile, getData, getPage, patchData, postData } from '@/services/api'
import type { ListParams } from '@/types/api'
import { type CancellationInput, type CancellationReasonCodeValue } from '@/lib/cancellation'

export type InvoiceStatus = 'draft' | 'issued' | 'cancelled'
export type InvoiceCondition = 'cash' | 'credit'
/** `credited`: saldada solo con notas de crédito registradas, sin pagos (P10). */
export type InvoicePaymentStatus = 'unpaid' | 'partial' | 'paid' | 'credited'
export type TaxRate = 0 | 5 | 10
/** COB-08: `advance` es una factura de anticipo; no cuenta como la factura de la OT (reglas 6.54). */
export type InvoiceKind = 'standard' | 'advance'

/** Línea de la factura: precios con IVA incluido, en guaraníes; `base_unit_price` es el precio sin IVA de la OT. */
export interface InvoiceItem {
  id: number
  source: { type: string; id: number }
  description: string
  quantity: string
  tax_rate: { value: TaxRate; label: string }
  base_unit_price: string
  unit_price: string
  gross_amount: string
  discount: string
  total: string
  /** COB-08: en la factura final, la línea que descuenta un anticipo (total negativo; no se edita). */
  advance_invoice: { id: number; number?: string | null } | null
}

export type CustomerContactField = 'address' | 'phone' | 'email'

export const CUSTOMER_CONTACT_FIELDS: Record<CustomerContactField, string> = {
  address: 'dirección',
  phone: 'teléfono',
  email: 'correo',
}

/** `InvoiceResource` (listado). Importes en guaraníes, con IVA incluido. */
export interface InvoiceSummary {
  id: number
  /** null hasta emitir. */
  number: string | null
  status: { value: InvoiceStatus; label: string }
  kind: { value: InvoiceKind; label: string }
  work_order_id: number
  work_order_code?: string
  client_id: number
  customer_name: string
  customer_tax_id: string | null
  condition: { value: InvoiceCondition; label: string }
  issue_date: string | null
  due_date: string | null
  total: string
  balance: string
  /** Solo en facturas emitidas. */
  payment_status: InvoicePaymentStatus | null
  created_at: string
}

/**
 * Copia de los datos del emisor en la factura (FAC-01). `establishment_address` y `establishment_city`: las del
 * establecimiento registrado (FAC-08); vacías en la casa matriz. Las copias anteriores a FAC-08 no traen la ciudad.
 */
export interface InvoiceIssuer {
  name: string | null
  legal_name: string | null
  tax_id: string | null
  activity: string | null
  address: string | null
  city: string | null
  phone: string | null
  email: string | null
  establishment_address: string | null
  establishment_city?: string | null
}

/** `ShowInvoiceResource`: totales por tasa e IVA liquidado los calcula el backend. */
export interface Invoice {
  id: number
  number: string | null
  status: { value: InvoiceStatus; label: string }
  kind: { value: InvoiceKind; label: string }
  /** COB-08: solo en una factura de anticipo; la factura final vigente que la descuenta, o `null`. */
  deducted_in?: { id: number; number: string | null; status: InvoiceStatus } | null
  work_order_id: number
  work_order_code?: string
  client_id: number
  stamp: { id: number | null; stamp_number: string | null; valid_from: string | null; valid_until: string | null }
  /**
   * FAC-01: si la factura tiene copia de los datos del emisor. `false` en una emitida antes de FAC-01 (su PDF muestra
   * los datos actuales con una leyenda); `null` en un borrador.
   */
  issuer_snapshot_available: boolean | null
  /** Datos del taller copiados al emitir (N-2); `null` sin copia. */
  issuer: InvoiceIssuer | null
  /**
   * Datos del cliente copiados al crear el borrador. `missing`: los de contacto que faltan (V10); no bloquean la
   * emisión, solo se avisan. El RUC o CI no entra: su falta bloquea la emisión.
   */
  customer: {
    name: string
    tax_id: string | null
    address: string | null
    phone: string | null
    email: string | null
    missing: CustomerContactField[]
  }
  condition: { value: InvoiceCondition; label: string }
  issue_date: string | null
  due_date: string | null
  /** Emitida y dentro del mes de emisión (V19); después solo admite notas de crédito. */
  is_cancellable: boolean
  items?: InvoiceItem[]
  totals: {
    exempt: string
    taxed_5: string
    taxed_10: string
    iva_5: string
    iva_10: string
    iva_total: string
    discount: string
    total: string
  }
  /**
   * El saldo descuenta pagos, notas de crédito (`credited_total`, P10) y retenciones (`withheld_total`, M12).
   * `vat_withholding_suggestion`: retención de IVA sugerida (30 % del IVA menos lo ya retenido); `null` si la factura
   * no admite retenciones (solo emitidas a crédito).
   */
  payment_summary: {
    paid_total: string
    credited_total: string
    withheld_total: string
    /** COB-07: saldos a favor aplicados a la factura. Solo en `GET /invoices/{id}`. */
    applied_credit_total?: string
    /** COB-09: lo que sus notas de crédito superaron y pasó a saldo a favor del cliente (vuelve a sumar al saldo). */
    generated_credit_total?: string
    balance: string
    status: InvoicePaymentStatus | null
    vat_withholding_suggestion: string | null
  }
  /** Solo en `GET /invoices/{id}`. */
  payments?: Payment[]
  /** Notas de crédito registradas sobre la factura, también las anuladas (P10). Solo en `GET /invoices/{id}`. */
  credit_notes?: CreditNote[]
  /** Retenciones registradas sobre la factura, también las anuladas (M12). Solo en `GET /invoices/{id}`. */
  withholdings?: Withholding[]
  /** COB-07: aplicaciones de saldos a favor recibidas, también las anuladas. Solo en `GET /invoices/{id}`. */
  credit_applications?: ClientCreditApplication[]
  /** COB-09: saldos a favor nacidos de sus notas de crédito. Solo en `GET /invoices/{id}`. */
  generated_credits?: ClientCredit[]
  issued_at: string | null
  issued_by: number | null
  cancelled_at: string | null
  cancelled_by: number | null
  cancellation_reason: string | null
  cancellation_reason_code: CancellationReasonCodeValue | null
  /** SEG-04: la solicitud de anulación pendiente de aprobación. Solo en `GET /invoices/{id}`. */
  pending_approval?: PendingApproval | null
  created_by: number
  created_at: string
  updated_at: string
}

export interface InvoiceInput {
  customer_name: string
  customer_tax_id: string | null
  customer_address: string | null
  customer_phone: string | null
  customer_email: string | null
  condition: InvoiceCondition
  /** Solo a crédito; al contado el backend la vacía. */
  due_date: string | null
}

export interface InvoiceItemInput {
  description: string
  tax_rate: TaxRate
  discount: number
}

export type CreditNoteStatus = 'registered' | 'cancelled'

/**
 * `InvoiceCreditNoteResource` (P10): nota de crédito emitida fuera del sistema y registrada sobre la factura. Importes
 * con IVA, en guaraníes, salvo `base_amount` (sin IVA). Inmutable: un registro mal cargado se anula con motivo.
 */
export interface CreditNote {
  id: number
  invoice_id: number
  number: string
  stamp_number: string | null
  issue_date: string
  reason: string
  /** FAC-03: tipo de motivo; `null` en las registradas antes. */
  reason_code: { value: CreditNoteReasonCode; label: string } | null
  /** FAC-01: si tiene copia de RUC y razón social del taller; `false` en una registrada antes de FAC-01. */
  issuer_snapshot_available: boolean
  issuer: { tax_id: string | null; legal_name: string | null } | null
  status: { value: CreditNoteStatus; label: string }
  total: string
  items?: { id: number; invoice_item_id: number; description: string; tax_rate: TaxRate; amount: string; base_amount: string }[]
  registered_by: { id: number; name: string } | null
  /** FAC-03: el administrador la comparó con el documento emitido. Una vez verificada, sus adjuntos no cambian. */
  verified_at: string | null
  verified_by: { id: number; name: string } | null
  /** FAC-03: adjuntos vigentes (PDF, XML o foto del documento emitido). */
  documents: CreditNoteDocument[]
  cancelled_at: string | null
  cancelled_by: { id: number; name: string } | null
  cancellation_reason: string | null
  cancellation_reason_code: CancellationReasonCodeValue | null
  /** SEG-04: la solicitud de anulación pendiente de aprobación. */
  pending_approval?: PendingApproval | null
  /** COB-09: el saldo a favor que nació de la nota porque superó el saldo de la factura, o `null`. */
  client_credit?: ClientCreditBrief | null
  created_at: string
}

/** `CreditNoteDocumentResource` (FAC-03): se baja solo por la API, con la descarga auditada. */
export interface CreditNoteDocument {
  id: number
  credit_note_id: number
  original_name: string
  mime: string
  size: number
  sha256: string
  notes: string | null
  uploaded_by: { id: number; name: string } | null
  created_at: string
}

export type CreditNoteReasonCode = 'return' | 'discount' | 'price_error' | 'service_not_rendered' | 'insurer_adjustment' | 'other'

/** Tipos de motivo de la nota de crédito (FAC-03), en el orden del backend. */
export const CREDIT_NOTE_REASON_CODES: Record<CreditNoteReasonCode, string> = {
  return: 'Devolución',
  discount: 'Descuento o bonificación',
  price_error: 'Error de precio o cantidad',
  service_not_rendered: 'Servicio no prestado',
  insurer_adjustment: 'Ajuste con la aseguradora',
  other: 'Otro',
}

/** Adjuntos de la nota: PDF, XML (con su declaración `<?xml …?>`) e imágenes, hasta 10 MB. El backend valida el contenido. */
export const CREDIT_NOTE_DOCUMENT_ACCEPT = '.pdf,.xml,.jpg,.jpeg,.png,.webp,application/pdf,text/xml,application/xml,image/jpeg,image/png,image/webp'
export const CREDIT_NOTE_DOCUMENT_MAX_BYTES = 10 * 1024 * 1024

export interface CreditNoteInput {
  number: string
  stamp_number: string | null
  issue_date: string
  reason: string
  reason_code: CreditNoteReasonCode | null
  items: { invoice_item_id: number; amount: number }[]
}

export const CREDIT_NOTE_STATUS: StatusMap = {
  registered: { label: 'Registrada', color: 'teal' },
  cancelled: { label: 'Anulada', color: 'red' },
}

/** Lo que le queda por acreditar a cada línea: su total menos lo acreditado en notas vigentes (guaraníes enteros). */
export function creditableByItem(invoice: Pick<Invoice, 'items' | 'credit_notes'>): Record<number, number> {
  const remaining: Record<number, number> = {}
  for (const item of invoice.items ?? []) remaining[item.id] = Math.round(Number(item.total))
  for (const note of invoice.credit_notes ?? []) {
    if (note.status.value !== 'registered') continue
    for (const line of note.items ?? []) {
      if (line.invoice_item_id in remaining) remaining[line.invoice_item_id] -= Math.round(Number(line.amount))
    }
  }
  return remaining
}

/** Cuerpo del registro: solo las líneas con importe mayor a 0; timbrado vacío → null (el backend lo exige, V18). */
export function creditNoteInput(
  values: { number: string; stamp_number: string; issue_date: string; reason: string; reason_code: CreditNoteReasonCode | '' },
  amounts: Record<number, string>,
): CreditNoteInput {
  return {
    number: values.number.trim(),
    stamp_number: values.stamp_number.trim() === '' ? null : values.stamp_number.trim(),
    issue_date: values.issue_date,
    reason: values.reason.trim(),
    reason_code: values.reason_code === '' ? null : values.reason_code,
    items: Object.entries(amounts)
      .map(([id, amount]) => ({ invoice_item_id: Number(id), amount: Number(amount.trim()) }))
      .filter((item) => Number.isFinite(item.amount) && item.amount > 0),
  }
}

export const creditNotesApi = {
  create: (invoiceId: number, body: CreditNoteInput) => postData<CreditNote>(`/invoices/${invoiceId}/credit-notes`, body),
  cancel: (invoiceId: number, id: number, input: CancellationInput): Promise<CancellationOutcome<CreditNote>> =>
    postCancellation<CreditNote>(`/invoices/${invoiceId}/credit-notes/${id}/cancel`, input),
  verify: (invoiceId: number, id: number) => postData<CreditNote>(`/invoices/${invoiceId}/credit-notes/${id}/verify`),
  uploadDocument: (invoiceId: number, id: number, file: File, notes: string) =>
    postData<CreditNoteDocument>(`/invoices/${invoiceId}/credit-notes/${id}/documents`, creditNoteDocumentFormData(file, notes)),
  downloadDocument: (invoiceId: number, id: number, document: Pick<CreditNoteDocument, 'id' | 'original_name'>) =>
    downloadFile(`/invoices/${invoiceId}/credit-notes/${id}/documents/${document.id}/download`, document.original_name),
  removeDocument: (invoiceId: number, id: number, documentId: number, reason: string) =>
    deleteData(`/invoices/${invoiceId}/credit-notes/${id}/documents/${documentId}`, { reason }),
}

export function creditNoteDocumentFormData(file: File, notes: string): FormData {
  const form = new FormData()
  form.append('file', file)
  const trimmed = notes.trim()
  if (trimmed) form.append('notes', trimmed)
  return form
}

export type WithholdingTax = 'vat' | 'income'
export type WithholdingStatus = 'registered' | 'cancelled'

/**
 * `InvoiceWithholdingResource` (M12): retención de IVA o renta que el cliente practicó sobre una factura a crédito. El
 * importe es el del comprobante, en guaraníes. Cancela saldo sin movimiento de caja. Inmutable: se anula con motivo.
 */
export interface Withholding {
  id: number
  invoice_id: number
  tax: { value: WithholdingTax; label: string }
  amount: string
  certificate_number: string
  certificate_stamp_number: string
  withholding_date: string
  status: { value: WithholdingStatus; label: string }
  registered_by: { id: number; name: string } | null
  cancelled_at: string | null
  cancelled_by: { id: number; name: string } | null
  cancellation_reason: string | null
  cancellation_reason_code: CancellationReasonCodeValue | null
  /** SEG-04: la solicitud de anulación pendiente de aprobación. */
  pending_approval?: PendingApproval | null
  /** CON-03: el lote de pago de la retención, o `null`. Una retención de un lote no se anula suelta. */
  payment_batch?: PaymentBatchRef | null
  created_at: string
}

export interface WithholdingInput {
  tax: WithholdingTax
  amount: number
  certificate_number: string
  certificate_stamp_number: string
  withholding_date: string
}

export const WITHHOLDING_STATUS: StatusMap = {
  registered: { label: 'Registrada', color: 'teal' },
  cancelled: { label: 'Anulada', color: 'red' },
}

export const WITHHOLDING_TAXES: Record<WithholdingTax, string> = {
  vat: 'IVA',
  income: 'Renta',
}

/** Cuerpo del registro: textos recortados e importe entero (el tope por saldo lo valida el backend). */
export function withholdingInput(values: {
  tax: WithholdingTax
  amount: string
  certificate_number: string
  certificate_stamp_number: string
  withholding_date: string
}): WithholdingInput {
  return {
    tax: values.tax,
    amount: Number(values.amount.trim()),
    certificate_number: values.certificate_number.trim(),
    certificate_stamp_number: values.certificate_stamp_number.trim(),
    withholding_date: values.withholding_date,
  }
}

export const withholdingsApi = {
  create: (invoiceId: number, body: WithholdingInput) => postData<Withholding>(`/invoices/${invoiceId}/withholdings`, body),
  cancel: (invoiceId: number, id: number, input: CancellationInput): Promise<CancellationOutcome<Withholding>> =>
    postCancellation<Withholding>(`/invoices/${invoiceId}/withholdings/${id}/cancel`, input),
}

export const INVOICE_STATUS: StatusMap = {
  draft: { label: 'Borrador', color: 'secondary' },
  issued: { label: 'Emitida', color: 'blue' },
  cancelled: { label: 'Anulada', color: 'red' },
}

export const INVOICE_PAYMENT_STATUS: StatusMap = {
  unpaid: { label: 'Pendiente', color: 'yellow' },
  partial: { label: 'Pago parcial', color: 'orange' },
  paid: { label: 'Pagada', color: 'green' },
  credited: { label: 'Acreditada', color: 'teal' },
}

export const INVOICE_CONDITIONS: Record<InvoiceCondition, string> = {
  cash: 'Contado',
  credit: 'Crédito',
}

export const TAX_RATES: Record<TaxRate, string> = {
  10: 'IVA 10%',
  5: 'IVA 5%',
  0: 'Exenta',
}

export const invoicesApi = {
  list: (params: ListParams) => getPage<InvoiceSummary>('/invoices', params),
  show: (id: number) => getData<Invoice>(`/invoices/${id}`),
  /** Borrador con lo realmente usado en la OT completada. */
  createFromWorkOrder: (workOrderId: number) => postData<Invoice>(`/work-orders/${workOrderId}/invoice`),
  update: (id: number, body: InvoiceInput) => patchData<Invoice>(`/invoices/${id}`, body),
  updateItem: (id: number, itemId: number, body: InvoiceItemInput) => patchData<Invoice>(`/invoices/${id}/items/${itemId}`, body),
  /** Sin timbrado: el único activo y vigente. */
  issue: (id: number, stampId: number | null) => postData<Invoice>(`/invoices/${id}/issue`, { invoice_stamp_id: stampId }),
  cancel: (id: number, input: CancellationInput): Promise<CancellationOutcome<Invoice>> => postCancellation<Invoice>(`/invoices/${id}/cancel`, input),
  remove: (id: number) => deleteData(`/invoices/${id}`),
  pdf: (invoice: Pick<Invoice, 'id' | 'number'>) => downloadFile(`/invoices/${invoice.id}/pdf`, `factura-${invoice.number ?? invoice.id}.pdf`),
  /** FAC-06: historial desde la auditoría, 25 por página, lo más reciente primero. Permiso `invoices.history`. */
  history: (id: number, page: number) => getPage<InvoiceHistoryEntry>(`/invoices/${id}/history`, { page }),
}

/** COB-08: `AdvanceInvoiceResource` (lista de anticipos). Guaraníes, con IVA incluido. */
export interface AdvanceInvoiceSummary extends InvoiceSummary {
  work_order: { id: number; code: string; status: { value: string; label: string } } | null
  /** La factura final vigente que lo descuenta, con el importe descontado (negativo). */
  deducted_in: { id: number; number: string | null; status: InvoiceStatus; amount: string } | null
  /** Días desde la emisión; solo si está emitida y todavía no se descontó (regla 24). */
  age_days: number | null
}

export interface AdvanceInvoiceInput {
  client_id: number
  /** Importe con IVA incluido, en guaraníes enteros. */
  amount: number
  /** Sin tasa: la de `invoice.default_tax_rate`. */
  tax_rate: TaxRate | null
  description: string | null
}

/** Cuerpo de `POST /work-orders/{id}/advance-invoices` desde los campos del formulario (texto). */
export function advanceInvoiceInput(values: { clientId: string; amount: string; taxRate: string; description: string }): AdvanceInvoiceInput {
  const amount = Number(values.amount)

  return {
    client_id: Number(values.clientId),
    amount: Number.isFinite(amount) ? Math.trunc(amount) : 0,
    tax_rate: values.taxRate === '' ? null : (Number(values.taxRate) as TaxRate),
    description: values.description.trim() === '' ? null : values.description.trim(),
  }
}

export const advanceInvoicesApi = {
  list: (params: ListParams) => getPage<AdvanceInvoiceSummary>('/advance-invoices', params),
  /** Borrador de una factura de anticipo de la OT, para uno de sus responsables (`advance_clients`). */
  create: (workOrderId: number, body: AdvanceInvoiceInput) => postData<Invoice>(`/work-orders/${workOrderId}/advance-invoices`, body),
}

/**
 * Registro del historial de la factura (FAC-06). El backend arma el resumen y los campos cambiados en español; sin IP,
 * navegador ni rutas internas.
 */
export interface InvoiceHistoryEntry {
  id: number
  event: { value: 'created' | 'updated' | 'deleted' | 'restored' | 'downloaded'; label: string }
  /** El documento del registro: la factura, una línea, un pago, una nota de crédito, un adjunto, una retención o una solicitud. */
  subject: { type: string; id: number; label: string }
  summary: string
  /** Solo en las modificaciones. */
  changes: { field: string; label: string; old: string | null; new: string | null }[]
  user: { id: number; name: string } | null
  created_at: string
}
