import type { StatusMap } from '@/components/ui/StatusBadge'
import type { DeductibleBillingMode } from '@/features/claims/api'
import type { ClaimStageValue } from '@/features/claims/stages'
import { statementParams, type Client, type ClientStatement, type StatementMovement, type StatementPendingInvoice, type StatementPeriod } from '@/features/clients/api'
import { nullIfEmpty } from '@/lib/forms'
import { deleteData, downloadFile, getData, getPage, patchData, postData, postWithMeta } from '@/services/api'
import type { ListParams } from '@/types/api'

export type InsurerStatus = 'active' | 'inactive'
export type InsurerContactRole = 'claims' | 'billing' | 'adjuster_coordination' | 'other'

/** `InsurerContactResource`. Un solo principal por aseguradora: marcar otro desmarca el anterior. */
export interface InsurerContact {
  id: number
  insurer_id: number
  name: string
  role: { value: InsurerContactRole; label: string }
  phone: string | null
  email: string | null
  is_primary: boolean
  notes: string | null
}

/** `InsurerResource` (listado). Razón social, RUC y contacto son los del cliente empresa vinculado. */
export interface InsurerSummary {
  id: number
  code: string
  status: { value: InsurerStatus; label: string }
  client?: { id: number; display_name: string; document_number: string; email: string; phone: string }
  payment_term_days: number | null
  contacts_count?: number
  created_at: string
}

/** `ShowInsurerResource`: el cliente empresa completo y los contactos. */
export interface Insurer {
  id: number
  code: string
  status: { value: InsurerStatus; label: string }
  client: Client
  payment_term_days: number | null
  /** SIN-03: plazo habitual de la autorización en días (propone la vigencia). */
  authorization_validity_days: number | null
  /** M10: modalidad del deducible por defecto de sus siniestros; y si el backend permite elegirla. */
  deductible_billing_mode?: { value: DeductibleBillingMode; label: string } | null
  deductible_net_mode_available?: boolean
  /** M11: avisos de cobro activados y a quién irían (contacto de Facturación o email del cliente); null sin email. */
  notify_invoice_due_soon: boolean
  notify_invoice_overdue: boolean
  billing_recipient: { name: string; email: string; source: 'contact' | 'client' } | null
  notes: string | null
  contacts: InsurerContact[]
  created_by: number | null
  created_at: string
  updated_at: string
}

export const INSURER_STATUS: StatusMap = {
  active: { label: 'Activa', color: 'green' },
  inactive: { label: 'Inactiva', color: 'secondary' },
}

export const INSURER_CONTACT_ROLES: Record<InsurerContactRole, string> = {
  claims: 'Siniestros',
  billing: 'Facturación',
  adjuster_coordination: 'Coordinación de peritos',
  other: 'Otro',
}

/** Valores del formulario de alta: un cliente empresa nuevo o uno existente. */
export interface InsurerFormValues {
  mode: 'new' | 'existing'
  client_id: number | null
  business_name: string
  document_number: string
  email: string
  phone: string
  address: string
  payment_term_days: string
  notes: string
}

/** Cuerpo de `POST insurers`: `client_id` o `client`, nunca los dos (el backend responde 422). */
export type InsurerInput = {
  payment_term_days: number | null
  notes: string | null
} & ({ client_id: number | null } | { client: { business_name: string; document_number: string; email: string; phone: string; address: string | null } })

export function insurerInput(values: InsurerFormValues): InsurerInput {
  const common = {
    payment_term_days: values.payment_term_days.trim() === '' ? null : Number(values.payment_term_days),
    notes: nullIfEmpty(values.notes),
  }

  if (values.mode === 'existing') return { ...common, client_id: values.client_id }

  return {
    ...common,
    client: {
      business_name: values.business_name.trim(),
      document_number: values.document_number.trim(),
      // El backend exige el email en minúsculas, como en el alta de un cliente.
      email: values.email.trim().toLowerCase(),
      phone: values.phone.trim(),
      address: nullIfEmpty(values.address),
    },
  }
}

export interface InsurerContactInput {
  name: string
  role: InsurerContactRole | ''
  phone: string | null
  email: string | null
  is_primary: boolean
  notes: string | null
}

/** `InsurerRequirementResource` (SIN-03, regla 12): solo informativo, nunca bloquea. */
export interface InsurerRequirement {
  id: number
  insurer_id: number
  name: string
  description: string | null
  stage: { value: ClaimStageValue; label: string } | null
  sort_order: number
  is_active: boolean
  /** Tiene marcas en algún siniestro: no se elimina, se desactiva. */
  in_use?: boolean
  created_at: string
  updated_at: string
}

export interface InsurerRequirementInput {
  name: string
  description: string | null
  stage: ClaimStageValue | null
  is_active: boolean
}

/** Cuerpo del alta o la edición de un requisito: textos recortados y vacíos como null. */
export function requirementInput(values: { name: string; description: string; stage: ClaimStageValue | ''; is_active: boolean }): InsurerRequirementInput {
  return {
    name: values.name.trim(),
    description: nullIfEmpty(values.description),
    stage: values.stage === '' ? null : values.stage,
    is_active: values.is_active,
  }
}

/** ASE-01 (regla 2): el siniestro de una factura que sale de un reparto. */
export interface StatementClaim {
  id: number
  code: string
  claim_number: string | null
  policy_number: string | null
  plate: string | null
  insured_name: string | null
}

export interface StatementAging {
  not_overdue: string
  days_1_30: string
  days_31_60: string
  days_61_90: string
  days_over_90: string
}

/**
 * Estado de cuenta por aseguradora (ASE-01, `GET insurers/{id}/statement`): el del cliente de la aseguradora, con el
 * siniestro de cada factura, la antigüedad, el plazo de pago y el saldo por siniestro. Todo lo calcula la API.
 */
export interface InsurerStatement extends Omit<ClientStatement, 'summary' | 'movements' | 'pending_invoices'> {
  insurer: {
    id: number
    code: string
    status: { value: InsurerStatus; label: string }
    payment_term_days: number | null
    billing_recipient: Insurer['billing_recipient']
  }
  summary: ClientStatement['summary'] & { payment_term_days: number | null; aging: StatementAging }
  movements: (StatementMovement & { claim: StatementClaim | null })[]
  pending_invoices: (StatementPendingInvoice & { claim: StatementClaim | null })[]
  by_claim: { claim: StatementClaim | null; invoices_count: number; balance: string; overdue: string; max_days_overdue: number }[]
}

/** ASE-02 (regla 9): los contactos que se sugieren en una gestión, primero los de Facturación (el orden del backend). */
export function collectionContacts(insurer: Pick<Insurer, 'contacts'>): string[] {
  const billing = insurer.contacts.filter((contact) => contact.role.value === 'billing')
  const others = insurer.contacts.filter((contact) => contact.role.value !== 'billing')

  return [...new Set([...billing, ...others].map((contact) => contact.name))]
}

export const insurersApi = {
  list: (params: ListParams) => getPage<InsurerSummary>('/insurers', params),
  show: (id: number) => getData<Insurer>(`/insurers/${id}`),
  /** `meta.warnings`: advertencias del alta, si el backend las manda. */
  create: (body: InsurerInput) => postWithMeta<Insurer, { warnings?: string[] }>('/insurers', body),
  update: (
    id: number,
    body: {
      payment_term_days: number | null
      authorization_validity_days?: number | null
      notes: string | null
      deductible_billing_mode?: DeductibleBillingMode | null
    },
  ) =>
    patchData<Insurer>(`/insurers/${id}`, body),
  /** M11: activa o apaga cada aviso de cobro (permiso `insurers.update`). */
  setNotifications: (id: number, body: { notify_invoice_due_soon?: boolean; notify_invoice_overdue?: boolean }) =>
    patchData<Insurer>(`/insurers/${id}`, body),
  remove: (id: number) => deleteData(`/insurers/${id}`),
  setStatus: (id: number, active: boolean) => postData<Insurer>(`/insurers/${id}/${active ? 'activate' : 'deactivate'}`),
  createContact: (id: number, body: InsurerContactInput) => postData<InsurerContact>(`/insurers/${id}/contacts`, body),
  updateContact: (id: number, contactId: number, body: InsurerContactInput) => patchData<InsurerContact>(`/insurers/${id}/contacts/${contactId}`, body),
  removeContact: (id: number, contactId: number) => deleteData(`/insurers/${id}/contacts/${contactId}`),
  requirements: (id: number) => getData<InsurerRequirement[]>(`/insurers/${id}/requirements`),
  createRequirement: (id: number, body: InsurerRequirementInput) => postData<InsurerRequirement>(`/insurers/${id}/requirements`, body),
  updateRequirement: (id: number, requirementId: number, body: Partial<InsurerRequirementInput> & { sort_order?: number }) =>
    patchData<InsurerRequirement>(`/insurers/${id}/requirements/${requirementId}`, body),
  removeRequirement: (id: number, requirementId: number) => deleteData(`/insurers/${id}/requirements/${requirementId}`),
  /** ASE-01: estado de cuenta (permiso `insurers.statement`), con el período y en CSV o PDF. */
  statement: (id: number, period: StatementPeriod) => getData<InsurerStatement>(`/insurers/${id}/statement`, { ...statementParams(period) }),
  downloadStatement: (id: number, format: 'csv' | 'pdf', period: StatementPeriod) =>
    downloadFile(`/insurers/${id}/statement`, `estado-de-cuenta-aseguradora-${id}.${format}`, { ...statementParams(period), format }),
}
