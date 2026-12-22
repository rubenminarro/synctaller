import { useState } from 'react'
import { IconBan, IconCircleCheck, IconFileDownload, IconPaperclip, IconReceiptRefund, IconTrash } from '@tabler/icons-react'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'
import { FormField, SelectField, TextareaField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { IconButton } from '@/components/ui/IconButton'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import {
  CREDIT_NOTE_DOCUMENT_ACCEPT,
  CREDIT_NOTE_DOCUMENT_MAX_BYTES,
  CREDIT_NOTE_REASON_CODES,
  CREDIT_NOTE_STATUS,
  creditableByItem,
  creditNoteInput,
  creditNotesApi,
  type CreditNote,
  type CreditNoteDocument,
  type CreditNoteReasonCode,
  type Invoice,
} from '@/features/invoices/api'
import { cancellationMessage } from '@/features/operation-approvals/api'
import { PendingApprovalNotice } from '@/features/operation-approvals/PendingApprovalNotice'
import { formatDate, formatDateTime, formatGuarani, todayInput } from '@/lib/format'
import { toast } from '@/lib/toast'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'
import { cancellationReasonText, type CancellationInput } from '@/lib/cancellation'

/**
 * Notas de crédito emitidas fuera del sistema (talonario u otro sistema) y registradas sobre la factura (P10). Se
 * registran con la factura emitida, por línea y hasta el saldo; un registro mal cargado se anula con motivo. FAC-03:
 * tipo de motivo, adjuntos del documento emitido y verificación del administrador (exige un adjunto; después los
 * adjuntos no cambian).
 */
export function CreditNotesCard({ invoice }: { invoice: Invoice }) {
  const { can } = useAuth()
  const [registering, setRegistering] = useState(false)
  const [cancelling, setCancelling] = useState<CreditNote | null>(null)
  const [verifying, setVerifying] = useState<CreditNote | null>(null)
  const notes = invoice.credit_notes ?? []
  // COB-09: también sobre lo cobrado; alcanza con que alguna línea tenga algo por acreditar.
  // COB-08: un anticipo descontado en la factura final no admite notas ni su anulación (ADVANCE_ALREADY_DEDUCTED).
  const deducted = Boolean(invoice.deducted_in)
  const canRegister = !deducted && invoice.status.value === 'issued' && Object.values(creditableByItem(invoice)).some((amount) => amount > 0) && can('invoice-credit-notes.store')

  const cancel = useApiMutation((input: CancellationInput) => creditNotesApi.cancel(invoice.id, cancelling?.id ?? 0, input), {
    invalidate: [['invoices'], ['work-orders'], ['operation-approvals']],
    // Con la política de SEG-04 puede quedar pendiente de aprobación (202).
    onSuccess: (outcome) => {
      toast.success(cancellationMessage(outcome, 'Nota de crédito anulada.'))
      setCancelling(null)
    },
  })

  const verify = useApiMutation(() => creditNotesApi.verify(invoice.id, verifying?.id ?? 0), {
    invalidate: [['invoices']],
    successMessage: 'Nota de crédito verificada.',
    onSuccess: () => setVerifying(null),
  })

  if (notes.length === 0 && !canRegister) return null

  return (
    <div className="card mt-3">
      <div className="card-header">
        <h3 className="card-title">Notas de crédito</h3>
        {canRegister && (
          <div className="card-actions">
            <button type="button" className="btn btn-sm btn-outline-primary" onClick={() => setRegistering(true)}>
              <IconReceiptRefund size={16} className="me-1" aria-hidden="true" />
              Registrar nota de crédito
            </button>
          </div>
        )}
      </div>
      {notes.length === 0 ? (
        <div className="card-body text-secondary small">
          Sin notas de crédito. SyncTaller no las emite: se registra la emitida en el talonario u otro sistema.
        </div>
      ) : (
        <div className="list-group list-group-flush">
          {notes.map((note) => (
            <div key={note.id} className="list-group-item">
              <div className="d-flex flex-wrap align-items-center gap-2">
                <strong>{note.number}</strong>
                {note.stamp_number && <span className="small text-secondary">timbrado {note.stamp_number}</span>}
                <span className="small text-secondary">{formatDate(note.issue_date)}</span>
                <StatusBadge value={note.status.value} map={CREDIT_NOTE_STATUS} />
                {note.status.value === 'registered' &&
                  (note.verified_at ? (
                    <span className="badge bg-green-lt">Verificada</span>
                  ) : (
                    <span className="badge bg-yellow-lt" title="El administrador todavía no la comparó con el documento emitido">
                      Sin verificar
                    </span>
                  ))}
                {!note.issuer_snapshot_available && (
                  <span className="badge bg-secondary-lt" title="Registrada antes de que el sistema copiara RUC y razón social del emisor">
                    Sin copia del emisor
                  </span>
                )}
                <span className="ms-auto fw-bold">{formatGuarani(note.total)}</span>
                {note.status.value === 'registered' && !note.verified_at && can('invoice-credit-notes.verify') && (
                  <button
                    type="button"
                    className="btn btn-sm btn-ghost-success"
                    disabled={note.documents.length === 0}
                    title={note.documents.length === 0 ? 'Adjunte el documento de la nota antes de verificarla' : undefined}
                    onClick={() => setVerifying(note)}
                  >
                    <IconCircleCheck size={16} className="me-1" aria-hidden="true" />
                    Verificar
                  </button>
                )}
                {note.status.value === 'registered' && !note.pending_approval && !deducted && can('invoice-credit-notes.cancel') && (
                  <button type="button" className="btn btn-sm btn-ghost-danger" onClick={() => setCancelling(note)}>
                    <IconBan size={16} className="me-1" aria-hidden="true" />
                    Anular
                  </button>
                )}
              </div>
              <div className="small mt-1">
                {note.reason_code && <strong>{note.reason_code.label}: </strong>}
                {note.reason}
              </div>
              {(note.items ?? []).map((line) => (
                <div key={line.id} className="small text-secondary d-flex justify-content-between">
                  <span>{line.description}</span>
                  <span>{formatGuarani(line.amount)}</span>
                </div>
              ))}
              <div className="small text-secondary mt-1">
                Registrada {formatDateTime(note.created_at)}
                {note.registered_by && ` por ${note.registered_by.name}`}
                {note.verified_at && ` · Verificada ${formatDateTime(note.verified_at)}${note.verified_by ? ` por ${note.verified_by.name}` : ''}`}
              </div>
              <CreditNoteDocuments invoice={invoice} note={note} />
              {note.pending_approval && <PendingApprovalNotice pending={note.pending_approval} invalidate={[['invoices']]} compact />}
              {note.status.value === 'cancelled' && (
                <div className="small text-red">
                  Anulada {formatDateTime(note.cancelled_at)}
                  {note.cancelled_by && ` por ${note.cancelled_by.name}`}: {cancellationReasonText(note.cancellation_reason, note.cancellation_reason_code)}
                </div>
              )}
            </div>
          ))}
        </div>
      )}

      {registering && <CreditNoteFormModal invoice={invoice} onClose={() => setRegistering(false)} />}
      <ConfirmDialog
        open={verifying !== null}
        title="Verificar nota de crédito"
        message={
          <>
            ¿Confirma que la nota <strong>{verifying?.number}</strong> coincide con el documento emitido? Después no se
            agregan ni se dan de baja adjuntos, y la verificación no se quita.
          </>
        }
        confirmLabel="Verificar"
        isLoading={verify.isPending}
        error={verify.error}
        onConfirm={() => verify.mutate()}
        onClose={() => setVerifying(null)}
      />
      <ConfirmDialog
        open={cancelling !== null}
        title="Anular nota de crédito"
        message={
          <>
            ¿Anular el registro de la nota <strong>{cancelling?.number}</strong>? El saldo de la factura vuelve a incluir lo
            acreditado. Es definitivo.
          </>
        }
        confirmLabel="Anular"
        variant="danger"
        reason={{ label: 'Motivo de la anulación', withCode: true }}
        isLoading={cancel.isPending}
        error={cancel.error}
        onConfirm={(reason, reasonCode) => cancel.mutate({ reason: reason ?? '', reason_code: reasonCode ?? null })}
        onClose={() => setCancelling(null)}
      />
    </div>
  )
}

export function CreditNoteFormModal({ invoice, onClose }: { invoice: Invoice; onClose: () => void }) {
  const remaining = creditableByItem(invoice)
  const items = (invoice.items ?? []).filter((item) => (remaining[item.id] ?? 0) > 0)
  const [values, setValues] = useState({ number: '', stamp_number: '', issue_date: todayInput(), reason: '', reason_code: '' as CreditNoteReasonCode | '' })
  const [amounts, setAmounts] = useState<Record<number, string>>({})
  const body = creditNoteInput(values, amounts)
  const total = body.items.reduce((sum, item) => sum + item.amount, 0)
  const balance = Number(invoice.payment_summary.balance)

  const mutation = useApiMutation(() => creditNotesApi.create(invoice.id, body), {
    invalidate: [['invoices'], ['work-orders'], ['client-credits']],
    onSuccess: (note) => {
      toast.success(
        note.client_credit
          ? `Nota de crédito registrada. ${formatGuarani(note.client_credit.amount)} quedaron como saldo a favor ${note.client_credit.code}.`
          : 'Nota de crédito registrada.',
      )
      onClose()
    },
  })
  const errors = validationErrors(mutation.error)
  const itemErrors = Object.entries(errors).filter(([field]) => field.startsWith('items'))
  const set = (field: keyof typeof values) => (event: { target: { value: string } }) => setValues((current) => ({ ...current, [field]: event.target.value }))

  return (
    <FormModal
      title={`Registrar nota de crédito · ${invoice.number}`}
      size="lg"
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
      submitLabel="Registrar"
    >
      <p className="text-secondary">
        Cargue la nota tal como se emitió fuera del sistema. Se acredita por línea; lo que supere el saldo de la factura
        ({formatGuarani(Math.max(balance, 0))}) queda como saldo a favor del cliente, sin anular los pagos.
      </p>
      <div className="row">
        <div className="col-12 col-md-4">
          <TextField label="Número" name="number" required maxLength={30} value={values.number} onChange={set('number')} errors={errors} />
        </div>
        <div className="col-12 col-md-4">
          <TextField label="Timbrado" name="stamp_number" required maxLength={30} value={values.stamp_number} onChange={set('stamp_number')} errors={errors} />
        </div>
        <div className="col-12 col-md-4">
          <TextField label="Fecha" name="issue_date" type="date" required max={todayInput()} value={values.issue_date} onChange={set('issue_date')} errors={errors} />
        </div>
      </div>
      <SelectField label="Tipo de motivo" name="reason_code" required value={values.reason_code} onChange={set('reason_code')} errors={errors}>
        <option value="">Seleccionar…</option>
        {Object.entries(CREDIT_NOTE_REASON_CODES).map(([value, label]) => (
          <option key={value} value={value}>
            {label}
          </option>
        ))}
      </SelectField>
      <TextareaField label="Motivo" name="reason" required rows={2} minLength={3} maxLength={1000} value={values.reason} onChange={set('reason')} errors={errors} />

      <div className="table-responsive">
        <table className="table table-vcenter table-sm mb-0">
          <thead>
            <tr>
              <th>Línea</th>
              <th className="text-end">Le queda</th>
              <th className="text-end">A acreditar (IVA incluido)</th>
            </tr>
          </thead>
          <tbody>
            {items.map((item) => (
              <tr key={item.id}>
                <td>
                  {item.description}
                  <div className="small text-secondary">{item.tax_rate.label}</div>
                </td>
                <td className="text-end text-nowrap">{formatGuarani(remaining[item.id])}</td>
                <td className="text-end" style={{ minWidth: '12rem' }}>
                  <div className="input-group input-group-sm">
                    <input
                      type="number"
                      min={0}
                      max={remaining[item.id]}
                      step={1}
                      className="form-control text-end"
                      aria-label={`Importe a acreditar: ${item.description}`}
                      value={amounts[item.id] ?? ''}
                      onChange={(event) => setAmounts((current) => ({ ...current, [item.id]: event.target.value }))}
                    />
                    <button
                      type="button"
                      className="btn btn-outline-secondary"
                      onClick={() => setAmounts((current) => ({ ...current, [item.id]: String(remaining[item.id]) }))}
                    >
                      Todo
                    </button>
                  </div>
                </td>
              </tr>
            ))}
          </tbody>
          <tfoot>
            <tr className="fw-bold">
              <td colSpan={2}>Total de la nota</td>
              <td className="text-end">{formatGuarani(total)}</td>
            </tr>
          </tfoot>
        </table>
      </div>
      {total > Math.max(balance, 0) && (
        <div className="alert alert-info py-2 mt-2 mb-0" role="status">
          Supera el saldo de la factura: unos {formatGuarani(total - Math.max(balance, 0))} quedarán como saldo a favor del cliente,
          para aplicar a otra factura o devolver. El importe exacto lo calcula el sistema al registrar.
        </div>
      )}
      {itemErrors.length > 0 && <div className="text-red small mt-1">{itemErrors[0][1][0]}</div>}
    </FormModal>
  )
}

function fileSize(bytes: number): string {
  return bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1).replace('.', ',')} MB`
}

/**
 * Adjuntos de la nota (FAC-03): PDF, XML o foto del documento emitido. Se bajan solo por la API (cada descarga queda en
 * la auditoría). Se agregan y se dan de baja (con motivo, el archivo se conserva) solo con la nota vigente y sin verificar.
 */
export function CreditNoteDocuments({ invoice, note }: { invoice: Invoice; note: CreditNote }) {
  const { can } = useAuth()
  const [uploading, setUploading] = useState(false)
  const [deleting, setDeleting] = useState<CreditNoteDocument | null>(null)
  const [downloadingId, setDownloadingId] = useState<number | null>(null)
  const editable = note.status.value === 'registered' && !note.verified_at

  const remove = useApiMutation((reason: string) => creditNotesApi.removeDocument(invoice.id, note.id, deleting?.id ?? 0, reason), {
    invalidate: [['invoices']],
    successMessage: 'Adjunto dado de baja. El archivo se conserva.',
    onSuccess: () => setDeleting(null),
  })

  const download = async (document: CreditNoteDocument) => {
    setDownloadingId(document.id)
    try {
      await creditNotesApi.downloadDocument(invoice.id, note.id, document)
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'No se pudo descargar el adjunto.')
    } finally {
      setDownloadingId(null)
    }
  }

  const canUpload = editable && can('credit-note-documents.store')
  if (note.documents.length === 0 && !canUpload) return null

  return (
    <div className="mt-2">
      {note.documents.map((document) => (
        <div key={document.id} className="d-flex align-items-center gap-2 small">
          <IconPaperclip size={14} className="text-secondary flex-shrink-0" aria-hidden="true" />
          <span className="text-break">{document.original_name}</span>
          <span className="text-secondary text-nowrap">
            {fileSize(document.size)}
            {document.uploaded_by && ` · ${document.uploaded_by.name}`}
          </span>
          {document.notes && <span className="text-secondary">· {document.notes}</span>}
          <span className="ms-auto d-flex">
            {can('credit-note-documents.download') && (
              <IconButton
                label={`Descargar ${document.original_name}`}
                icon={IconFileDownload}
                disabled={downloadingId === document.id}
                onClick={() => void download(document)}
              />
            )}
            {editable && can('credit-note-documents.destroy') && (
              <IconButton label={`Dar de baja ${document.original_name}`} icon={IconTrash} variant="danger" onClick={() => setDeleting(document)} />
            )}
          </span>
        </div>
      ))}
      {canUpload && (
        <button type="button" className="btn btn-sm btn-ghost-primary mt-1" onClick={() => setUploading(true)}>
          <IconPaperclip size={16} className="me-1" aria-hidden="true" />
          Adjuntar documento
        </button>
      )}
      {uploading && <CreditNoteDocumentModal invoice={invoice} note={note} onClose={() => setUploading(false)} />}
      <ConfirmDialog
        open={deleting !== null}
        title="Dar de baja el adjunto"
        message={
          <>
            ¿Dar de baja <strong>{deleting?.original_name}</strong>? Deja de listarse y de poder descargarse; el archivo se conserva.
          </>
        }
        confirmLabel="Dar de baja"
        variant="danger"
        reason={{ label: 'Motivo', field: 'reason' }}
        isLoading={remove.isPending}
        error={remove.error}
        onConfirm={(reason) => remove.mutate(reason ?? '')}
        onClose={() => setDeleting(null)}
      />
    </div>
  )
}

export function CreditNoteDocumentModal({ invoice, note, onClose }: { invoice: Invoice; note: CreditNote; onClose: () => void }) {
  const [file, setFile] = useState<File | null>(null)
  const [notes, setNotes] = useState('')
  const [localError, setLocalError] = useState<string | null>(null)

  const mutation = useApiMutation(() => creditNotesApi.uploadDocument(invoice.id, note.id, file as File, notes), {
    invalidate: [['invoices']],
    successMessage: 'Adjunto subido.',
    onSuccess: onClose,
  })
  const errors = validationErrors(mutation.error)

  const submit = () => {
    // Ayuda de UX: el backend valida el contenido real, la extensión y el tamaño.
    if (!file) return setLocalError('Elija un archivo.')
    if (file.size > CREDIT_NOTE_DOCUMENT_MAX_BYTES) return setLocalError('El archivo supera los 10 MB.')
    setLocalError(null)
    mutation.mutate()
  }

  return (
    <FormModal title={`Adjuntar documento · nota ${note.number}`} onClose={onClose} onSubmit={submit} isSubmitting={mutation.isPending} submitLabel="Subir">
      <FormField label="Archivo" required hint="PDF, XML, JPG, PNG o WEBP, hasta 10 MB." error={localError ? [localError] : errors?.file}>
        <input
          type="file"
          name="file"
          className="form-control"
          accept={CREDIT_NOTE_DOCUMENT_ACCEPT}
          aria-label="Archivo"
          onChange={(event) => setFile(event.target.files?.[0] ?? null)}
        />
      </FormField>
      <TextareaField label="Notas" name="notes" rows={2} maxLength={500} value={notes} onChange={(event) => setNotes(event.target.value)} errors={errors} />
    </FormModal>
  )
}
