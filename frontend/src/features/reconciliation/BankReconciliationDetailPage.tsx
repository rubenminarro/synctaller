import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconBan, IconFileDownload, IconLock, IconPaperclip, IconPencil, IconPlus, IconTrash } from '@tabler/icons-react'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { FormField, TextareaField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { IconButton } from '@/components/ui/IconButton'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { ReconciliationFormModal } from '@/features/reconciliation/BankReconciliationsPage'
import {
  BANK_RECONCILIATION_STATUS,
  RECONCILIATION_DOCUMENT_ACCEPT,
  RECONCILIATION_DOCUMENT_MAX_BYTES,
  RECONCILIATION_INVALIDATE,
  bankReconciliationsApi,
  type BankReconciliationDetail,
  type CandidateMovement,
  type MovementInfo,
  type ReconciliationDocument,
  type ReconciliationItem,
  type UnregisteredLine,
} from '@/features/reconciliation/api'
import { cancellationReasonText, type CancellationInput } from '@/lib/cancellation'
import { formatDate, formatDateTime, formatGuarani } from '@/lib/format'
import { toNumber } from '@/lib/forms'
import { toast } from '@/lib/toast'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

/**
 * Detalle de una conciliación (CON-04): la cabecera con los totales que calcula el backend, los movimientos del sistema
 * para marcar o desmarcar, las partidas del extracto sin registro y el extracto adjunto. Cerrada o anulada, es de solo
 * lectura.
 */
export function BankReconciliationDetailPage() {
  const { id } = useParams()
  const reconciliationId = Number(id)
  const query = useQuery({ queryKey: ['bank-reconciliations', reconciliationId], queryFn: () => bankReconciliationsApi.show(reconciliationId) })
  const reconciliation = query.data

  return (
    <>
      <PageHeader
        pretitle="Conciliaciones bancarias"
        title={reconciliation ? `${reconciliation.bank_account?.name} · ${formatDate(reconciliation.period_start)} al ${formatDate(reconciliation.period_end)}` : 'Conciliación'}
      />
      <PageBody>
        {reconciliation ? (
          <ReconciliationDetail reconciliation={reconciliation} />
        ) : query.error ? (
          <ErrorState error={query.error} onRetry={() => void query.refetch()} />
        ) : (
          <LoadingState />
        )}
      </PageBody>
    </>
  )
}

function ReconciliationDetail({ reconciliation }: { reconciliation: BankReconciliationDetail }) {
  const { can } = useAuth()
  const [editing, setEditing] = useState(false)
  const [closing, setClosing] = useState(false)
  const [cancelling, setCancelling] = useState(false)
  const open = reconciliation.status.value === 'open'
  const editable = open && can('bank-reconciliations.store')
  const totals = reconciliation.totals

  const close = useApiMutation(() => bankReconciliationsApi.close(reconciliation.id), {
    invalidate: RECONCILIATION_INVALIDATE,
    successMessage: 'Conciliación cerrada: queda en el historial y no admite cambios.',
    onSuccess: () => setClosing(false),
  })
  const cancel = useApiMutation((input: CancellationInput) => bankReconciliationsApi.cancel(reconciliation.id, input), {
    invalidate: RECONCILIATION_INVALIDATE,
    successMessage: 'Conciliación anulada: sus movimientos vuelven a estar sin conciliar.',
    onSuccess: () => setCancelling(false),
  })

  return (
    <>
      <div className="row row-cards mb-3">
        <div className="col-lg-6">
          <div className="card">
            <div className="card-header">
              <h3 className="card-title">Extracto</h3>
              <div className="card-actions">
                {editable && (
                  <button type="button" className="btn btn-sm btn-outline-secondary me-1" onClick={() => setEditing(true)}>
                    <IconPencil size={16} className="me-1" aria-hidden="true" />
                    Editar
                  </button>
                )}
                {editable && (
                  <button type="button" className="btn btn-sm btn-primary me-1" onClick={() => setClosing(true)}>
                    <IconLock size={16} className="me-1" aria-hidden="true" />
                    Cerrar conciliación
                  </button>
                )}
                {reconciliation.status.value !== 'cancelled' && can('bank-reconciliations.cancel') && (
                  <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setCancelling(true)}>
                    <IconBan size={16} className="me-1" aria-hidden="true" />
                    Anular
                  </button>
                )}
              </div>
            </div>
            <div className="card-body">
              <dl className="row mb-0">
                <dt className="col-5">Estado</dt>
                <dd className="col-7">
                  <StatusBadge value={reconciliation.status.value} map={BANK_RECONCILIATION_STATUS} />
                </dd>
                <dt className="col-5">Cuenta</dt>
                <dd className="col-7">
                  {reconciliation.bank_account?.name}
                  {reconciliation.bank_account && !reconciliation.bank_account.is_active && <span className="badge bg-secondary-lt ms-1">Inactiva</span>}
                  <div className="small text-secondary">
                    {reconciliation.bank_account?.bank_name} · {reconciliation.bank_account?.account_number}
                  </div>
                </dd>
                <dt className="col-5">Período</dt>
                <dd className="col-7">
                  {formatDate(reconciliation.period_start)} al {formatDate(reconciliation.period_end)}
                </dd>
                {reconciliation.statement_reference && (
                  <>
                    <dt className="col-5">Referencia</dt>
                    <dd className="col-7">{reconciliation.statement_reference}</dd>
                  </>
                )}
                <dt className="col-5">Abrió</dt>
                <dd className="col-7">
                  {formatDateTime(reconciliation.created_at)}
                  {reconciliation.created_by && <div className="small text-secondary">{reconciliation.created_by.name}</div>}
                </dd>
                {reconciliation.closed_at && (
                  <>
                    <dt className="col-5">Cerró</dt>
                    <dd className="col-7">
                      {formatDateTime(reconciliation.closed_at)}
                      {reconciliation.closed_by && <div className="small text-secondary">{reconciliation.closed_by.name}</div>}
                    </dd>
                  </>
                )}
                {reconciliation.notes && (
                  <>
                    <dt className="col-5">Notas</dt>
                    <dd className="col-7">{reconciliation.notes}</dd>
                  </>
                )}
                {reconciliation.status.value === 'cancelled' && (
                  <>
                    <dt className="col-12 text-red">Anulada el {formatDateTime(reconciliation.cancelled_at)}</dt>
                    <dd className="col-12">
                      {cancellationReasonText(reconciliation.cancellation_reason, reconciliation.cancellation_reason_code)}
                      {reconciliation.cancelled_by && <div className="small text-secondary">{reconciliation.cancelled_by.name}</div>}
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
              <h3 className="card-title">Totales</h3>
              <div className="card-actions small text-secondary">{open ? 'Al momento' : reconciliation.closed_at ? 'Guardados al cerrar' : 'Guardados al anular'}</div>
            </div>
            <div className="card-body">
              <dl className="row mb-0">
                <dt className="col-7">Conciliado ({totals.reconciled_count})</dt>
                <dd className="col-5 text-end" data-testid="total-reconciled">
                  {formatGuarani(totals.reconciled_amount)}
                </dd>
                <dt className="col-7">Partidas del extracto sin registro</dt>
                <dd className="col-5 text-end">{formatGuarani(totals.unregistered_amount)}</dd>
                <dt className="col-7 border-top pt-2">Total de créditos según la conciliación</dt>
                <dd className="col-5 text-end border-top pt-2 fw-bold" data-testid="total-credits">
                  {formatGuarani(totals.statement_credits_total)}
                </dd>
                <dt className="col-7">Sin conciliar ({totals.unreconciled_count})</dt>
                <dd className="col-5 text-end">{formatGuarani(totals.unreconciled_amount)}</dd>
              </dl>
              <div className="small text-secondary mt-2">
                Compare el total de créditos con la suma de los créditos del extracto. Lo sin conciliar son movimientos del
                sistema que el extracto no muestra: quedan pendientes para la próxima conciliación de la cuenta.
              </div>
            </div>
          </div>
        </div>
      </div>

      {open ? <CandidateMovements reconciliation={reconciliation} editable={editable} /> : <MarkedMovements items={reconciliation.items} cancelled={reconciliation.status.value === 'cancelled'} />}
      <UnregisteredLines reconciliation={reconciliation} editable={editable} />
      <Documents reconciliation={reconciliation} editable={editable} />

      {editing && <ReconciliationFormModal reconciliation={reconciliation} onClose={() => setEditing(false)} />}
      <ConfirmDialog
        open={closing}
        title="Cerrar la conciliación"
        message={
          <>
            Se guardan los totales y la conciliación no admite más cambios: para corregirla, el administrador la anula y se
            hace de nuevo.
            {totals.unreconciled_count > 0 && (
              <div className="mt-2">
                Quedan <strong>{totals.unreconciled_count}</strong> movimiento(s) sin conciliar ({formatGuarani(totals.unreconciled_amount)}): pasan
                a la próxima conciliación de la cuenta.
              </div>
            )}
          </>
        }
        confirmLabel="Cerrar conciliación"
        isLoading={close.isPending}
        error={close.error}
        onConfirm={() => close.mutate()}
        onClose={() => setClosing(false)}
      />
      <ConfirmDialog
        open={cancelling}
        title="Anular la conciliación"
        message="Sus movimientos vuelven a estar sin conciliar y se pueden marcar en otra conciliación. Nada se reabre: se anula y se hace de nuevo."
        confirmLabel="Anular"
        variant="danger"
        reason={{ withCode: true }}
        isLoading={cancel.isPending}
        error={cancel.error}
        onConfirm={(reason, reasonCode) => cancel.mutate({ reason: reason ?? '', reason_code: reasonCode ?? null })}
        onClose={() => setCancelling(false)}
      />
    </>
  )
}

function MovementCell({ movement }: { movement: Pick<MovementInfo, 'type' | 'type_label' | 'code' | 'reference' | 'payer' | 'payment_batch_id'> | null }) {
  if (!movement) return <span className="text-secondary">—</span>

  const code = movement.type === 'payment_batch_settlement' && movement.payment_batch_id ? (
    <Link to={`/payment-batches/${movement.payment_batch_id}`}>{movement.code}</Link>
  ) : (
    movement.code
  )

  return (
    <>
      <div>
        {movement.type_label} {code && <>· {code}</>}
      </div>
      <div className="small text-secondary">{[movement.payer, movement.reference].filter(Boolean).join(' · ')}</div>
    </>
  )
}

/**
 * Movimientos del sistema de la cuenta (regla 4): los marcados aquí y los sin conciliar hasta el fin del período. Una
 * casilla marca o desmarca; la fecha en el extracto se anota antes de marcar, si difiere.
 */
function CandidateMovements({ reconciliation, editable }: { reconciliation: BankReconciliationDetail; editable: boolean }) {
  const [page, setPage] = useState(1)
  const [statementDates, setStatementDates] = useState<Record<string, string>>({})
  const params = { page, per_page: 50 }
  const query = useQuery({
    queryKey: ['bank-reconciliations', reconciliation.id, 'movements', params],
    queryFn: () => bankReconciliationsApi.movements(reconciliation.id, params),
    placeholderData: keepPreviousData,
  })

  const toggle = useApiMutation(
    (movement: CandidateMovement) =>
      movement.item
        ? bankReconciliationsApi.unmark(reconciliation.id, movement.item.id)
        : bankReconciliationsApi.mark(reconciliation.id, [
            { type: movement.type, id: movement.id, statement_date: statementDates[movement.key] || null },
          ]),
    { invalidate: RECONCILIATION_INVALIDATE }
  )

  const columns: Column<CandidateMovement>[] = [
    {
      key: 'check',
      header: <span className="visually-hidden">Conciliado</span>,
      className: 'w-1',
      render: (movement) => (
        <input
          type="checkbox"
          className="form-check-input m-0"
          aria-label={`${movement.item ? 'Desmarcar' : 'Marcar'} ${movement.type_label} de ${formatGuarani(movement.amount)} del ${formatDate(movement.credited_on)}`}
          checked={movement.item !== null}
          disabled={!editable || toggle.isPending}
          onChange={() => toggle.mutate(movement)}
        />
      ),
    },
    { key: 'movement', header: 'Movimiento', render: (movement) => <MovementCell movement={movement} /> },
    {
      key: 'date',
      header: 'Acreditación',
      className: 'text-nowrap',
      render: (movement) => (
        <>
          <div>{formatDate(movement.credited_on)}</div>
          {movement.is_carried_over && <span className="badge bg-yellow-lt">De un período anterior</span>}
        </>
      ),
    },
    {
      key: 'statement',
      header: 'Fecha en el extracto',
      render: (movement) =>
        movement.item ? (
          movement.item.statement_date ? formatDate(movement.item.statement_date) : <span className="text-secondary">La misma</span>
        ) : editable ? (
          <input
            type="date"
            className="form-control form-control-sm"
            aria-label={`Fecha en el extracto de ${movement.type_label} ${movement.code ?? ''}`}
            value={statementDates[movement.key] ?? ''}
            onChange={(event) => setStatementDates({ ...statementDates, [movement.key]: event.target.value })}
          />
        ) : (
          <span className="text-secondary">—</span>
        ),
    },
    { key: 'amount', header: 'Importe', className: 'text-end text-nowrap', render: (movement) => formatGuarani(movement.amount) },
  ]

  return (
    <div className="mb-3">
      <DataTable
        title="Movimientos del sistema"
        columns={columns}
        rows={query.data?.items}
        rowKey={(movement) => movement.key}
        isLoading={query.isFetching}
        error={query.error}
        onRetry={() => void query.refetch()}
        pagination={query.data?.pagination}
        onPageChange={setPage}
        emptyMessage="La cuenta no tiene movimientos sin conciliar hasta el fin del período."
      />
      <div className="small text-secondary mt-2">
        Marque cada movimiento que encuentre en el extracto, por el mismo importe. Si el extracto muestra otro importe, la
        acreditación está mal cargada: no se marca y el administrador la anula para cargarla de nuevo.
      </div>
    </div>
  )
}

/** Cerrada o anulada: los movimientos que se marcaron, de solo lectura (anulada, ya liberados). */
function MarkedMovements({ items, cancelled }: { items: ReconciliationItem[]; cancelled: boolean }) {
  const columns: Column<ReconciliationItem>[] = [
    { key: 'movement', header: 'Movimiento', render: (item) => <MovementCell movement={item.movement} /> },
    {
      key: 'date',
      header: 'Acreditación',
      className: 'text-nowrap',
      render: (item) => (
        <>
          <div>{formatDate(item.credited_on)}</div>
          {item.is_carried_over && <span className="badge bg-yellow-lt">De un período anterior</span>}
        </>
      ),
    },
    {
      key: 'statement',
      header: 'Fecha en el extracto',
      render: (item) => (item.statement_date ? formatDate(item.statement_date) : <span className="text-secondary">La misma</span>),
    },
    { key: 'amount', header: 'Importe', className: 'text-end text-nowrap', render: (item) => formatGuarani(item.amount) },
  ]

  return (
    <div className="mb-3">
      <DataTable title={cancelled ? 'Movimientos que se marcaron' : 'Movimientos conciliados'} columns={columns} rows={items} rowKey={(item) => item.id} emptyMessage="No se marcó ningún movimiento." />
    </div>
  )
}

/** Créditos del extracto que el sistema no tiene (regla 7): informativos, no crean cobros. */
function UnregisteredLines({ reconciliation, editable }: { reconciliation: BankReconciliationDetail; editable: boolean }) {
  const [adding, setAdding] = useState(false)
  const remove = useApiMutation((line: UnregisteredLine) => bankReconciliationsApi.removeLine(reconciliation.id, line.id), {
    invalidate: RECONCILIATION_INVALIDATE,
    successMessage: 'Partida quitada.',
  })

  const columns: Column<UnregisteredLine>[] = [
    { key: 'date', header: 'Fecha', className: 'text-nowrap', render: (line) => formatDate(line.statement_date) },
    { key: 'description', header: 'Descripción', render: (line) => line.description },
    { key: 'amount', header: 'Importe', className: 'text-end text-nowrap', render: (line) => formatGuarani(line.amount) },
    ...(editable
      ? [
          {
            key: 'actions',
            header: <span className="visually-hidden">Acciones</span>,
            className: 'w-1',
            render: (line: UnregisteredLine) => (
              <IconButton label={`Quitar la partida ${line.description}`} icon={IconTrash} variant="danger" disabled={remove.isPending} onClick={() => remove.mutate(line)} />
            ),
          },
        ]
      : []),
  ]

  return (
    <div className="mb-3">
      <DataTable
        title="Partidas del extracto sin registro"
        columns={columns}
        rows={reconciliation.unregistered_lines}
        rowKey={(line) => line.id}
        emptyMessage="No se anotaron partidas."
        toolbar={
          editable && (
            <button type="button" className="btn btn-sm btn-outline-primary" onClick={() => setAdding(true)}>
              <IconPlus size={16} className="me-1" aria-hidden="true" />
              Anotar partida
            </button>
          )
        }
      />
      <div className="small text-secondary mt-2">
        Créditos que el extracto muestra y el sistema no tiene: una transferencia sin identificar, un depósito, un interés.
        Son informativos: no crean cobros ni saldos a favor.
      </div>
      {adding && <UnregisteredLineModal reconciliationId={reconciliation.id} onClose={() => setAdding(false)} />}
    </div>
  )
}

function UnregisteredLineModal({ reconciliationId, onClose }: { reconciliationId: number; onClose: () => void }) {
  const [values, setValues] = useState({ statement_date: '', amount: '', description: '' })
  const mutation = useApiMutation(
    () => bankReconciliationsApi.addLine(reconciliationId, { statement_date: values.statement_date, amount: toNumber(values.amount), description: values.description.trim() }),
    { invalidate: RECONCILIATION_INVALIDATE, successMessage: 'Partida anotada.', onSuccess: onClose }
  )
  const errors = validationErrors(mutation.error)
  const set = (field: keyof typeof values) => (event: { target: { value: string } }) => setValues({ ...values, [field]: event.target.value })

  return (
    <FormModal title="Anotar una partida del extracto" onClose={onClose} onSubmit={() => mutation.mutate()} isSubmitting={mutation.isPending} submitLabel="Anotar">
      <div className="row">
        <div className="col-sm-6">
          <TextField label="Fecha en el extracto" name="statement_date" type="date" required value={values.statement_date} onChange={set('statement_date')} errors={errors} />
        </div>
        <div className="col-sm-6">
          <TextField label="Importe" name="amount" type="number" min={1} step={1} required value={values.amount} onChange={set('amount')} errors={errors} />
        </div>
      </div>
      <TextField label="Descripción" name="description" required maxLength={255} value={values.description} onChange={set('description')} errors={errors} />
    </FormModal>
  )
}

/** El extracto adjunto (P-8): opcional, uno o varios, en PDF o imagen. */
function Documents({ reconciliation, editable }: { reconciliation: BankReconciliationDetail; editable: boolean }) {
  const [uploading, setUploading] = useState(false)
  const [downloadingId, setDownloadingId] = useState<number | null>(null)

  const download = async (document: ReconciliationDocument) => {
    setDownloadingId(document.id)
    try {
      await bankReconciliationsApi.downloadDocument(reconciliation.id, document)
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'No se pudo descargar el adjunto.')
    } finally {
      setDownloadingId(null)
    }
  }

  return (
    <div className="card">
      <div className="card-header">
        <h3 className="card-title">Extracto adjunto</h3>
        {editable && (
          <div className="card-actions">
            <button type="button" className="btn btn-sm btn-outline-primary" onClick={() => setUploading(true)}>
              <IconPaperclip size={16} className="me-1" aria-hidden="true" />
              Adjuntar extracto
            </button>
          </div>
        )}
      </div>
      <div className="card-body">
        {reconciliation.documents.length === 0 && <div className="small text-secondary">No se adjuntó el extracto.</div>}
        {reconciliation.documents.map((document) => (
          <div key={document.id} className="d-flex align-items-center gap-2 small">
            <IconPaperclip size={14} className="text-secondary flex-shrink-0" aria-hidden="true" />
            <span className="text-break">{document.original_name}</span>
            <span className="text-secondary text-nowrap">
              {Math.max(1, Math.round(document.size / 1024))} KB
              {document.uploaded_by && ` · ${document.uploaded_by.name}`}
            </span>
            {document.notes && <span className="text-secondary">· {document.notes}</span>}
            <span className="ms-auto">
              <IconButton label={`Descargar ${document.original_name}`} icon={IconFileDownload} disabled={downloadingId === document.id} onClick={() => void download(document)} />
            </span>
          </div>
        ))}
      </div>
      {uploading && <UploadModal reconciliationId={reconciliation.id} onClose={() => setUploading(false)} />}
    </div>
  )
}

function UploadModal({ reconciliationId, onClose }: { reconciliationId: number; onClose: () => void }) {
  const [file, setFile] = useState<File | null>(null)
  const [notes, setNotes] = useState('')
  const [localError, setLocalError] = useState<string | null>(null)

  const mutation = useApiMutation(() => bankReconciliationsApi.uploadDocument(reconciliationId, file as File, notes), {
    invalidate: [['bank-reconciliations']],
    successMessage: 'Extracto adjuntado.',
    onSuccess: onClose,
  })
  const errors = validationErrors(mutation.error)

  const submit = () => {
    // Ayuda de UX: el backend valida el contenido real, la extensión y el tamaño.
    if (!file) return setLocalError('Elija un archivo.')
    if (file.size > RECONCILIATION_DOCUMENT_MAX_BYTES) return setLocalError('El archivo supera los 10 MB.')
    setLocalError(null)
    mutation.mutate()
  }

  return (
    <FormModal title="Adjuntar el extracto" onClose={onClose} onSubmit={submit} isSubmitting={mutation.isPending} submitLabel="Subir">
      <FormField label="Archivo" required hint="PDF, JPG, PNG o WEBP, hasta 10 MB." error={localError ? [localError] : errors?.file}>
        <input
          type="file"
          name="file"
          className="form-control"
          accept={RECONCILIATION_DOCUMENT_ACCEPT}
          aria-label="Archivo"
          onChange={(event) => setFile(event.target.files?.[0] ?? null)}
        />
      </FormField>
      <TextareaField label="Notas" name="notes" rows={2} maxLength={500} value={notes} onChange={(event) => setNotes(event.target.value)} errors={errors} />
    </FormModal>
  )
}
