import { useState } from 'react'
import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconBan, IconEye, IconFileDownload, IconPaperclip, IconTrash } from '@tabler/icons-react'
import { ConfirmDialog } from '@/components/ui/ConfirmDialog'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { FormField, TextareaField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { IconButton } from '@/components/ui/IconButton'
import { Modal } from '@/components/ui/Modal'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import {
  CARD_SETTLEMENT_DOCUMENT_ACCEPT,
  CARD_SETTLEMENT_DOCUMENT_MAX_BYTES,
  CARD_SETTLEMENT_STATUS,
  cardSettlementsApi,
  type CardSettlement,
  type CardSettlementDetail,
  type CardSettlementDocument,
} from '@/features/payment-settlements/api'
import { cancellationReasonText, type CancellationInput } from '@/lib/cancellation'
import { formatDate, formatGuarani } from '@/lib/format'
import { ReconciledBadge } from '@/features/reconciliation/ReconciledBadge'
import { toast } from '@/lib/toast'
import { useApiMutation } from '@/lib/useApiMutation'
import { useListParams } from '@/lib/useListParams'
import { validationErrors } from '@/services/api'

const INVALIDATE = [['payment-settlements'], ['card-settlements'], ['payments'], ['invoices'], ['operation-approvals']]

/**
 * Liquidaciones de tarjeta (CON-02b): la lista con sus totales, y el detalle con una línea por cobro, la
 * factura-liquidación adjunta y la anulación (solo administrador). No se editan: se anulan y se cargan de nuevo.
 */
export function CardSettlementsTable() {
  const list = useListParams()
  const [status, setStatus] = useState('')
  const [viewing, setViewing] = useState<number | null>(null)

  const params = { ...list.params, status }
  const query = useQuery({
    queryKey: ['card-settlements', 'list', params],
    queryFn: () => cardSettlementsApi.list(params),
    placeholderData: keepPreviousData,
  })

  const columns: Column<CardSettlement>[] = [
    {
      key: 'document',
      header: 'Liquidación',
      render: (settlement) => (
        <>
          <div>{settlement.document_number}</div>
          <div className="small text-secondary">
            {settlement.processor?.name} · {settlement.lines_count} cobro(s)
          </div>
        </>
      ),
    },
    {
      key: 'credited',
      header: 'Acreditación',
      render: (settlement) => (
        <>
          <div>{formatDate(settlement.credited_on)}</div>
          <div className="small text-secondary">{settlement.bank_account?.name}</div>
        </>
      ),
    },
    {
      key: 'amounts',
      header: 'Bruto / neto',
      className: 'text-end text-nowrap',
      render: (settlement) => (
        <>
          <div>{formatGuarani(settlement.gross_amount)}</div>
          <div className="small text-secondary">neto {formatGuarani(settlement.credited_amount)}</div>
          {Number(settlement.difference_amount) !== 0 && (
            <div className="small text-warning">diferencia {formatGuarani(settlement.difference_amount)}</div>
          )}
        </>
      ),
    },
    {
      key: 'status',
      header: 'Estado',
      render: (settlement) => (
        <>
          <StatusBadge value={settlement.status.value} map={CARD_SETTLEMENT_STATUS} />
          <ReconciledBadge reconciliation={settlement.reconciliation} />
          <div className="small text-secondary text-truncate" style={{ maxWidth: '18rem' }}>
            {settlement.status.value === 'cancelled'
              ? cancellationReasonText(settlement.cancellation_reason, settlement.cancellation_reason_code)
              : settlement.difference_reason}
          </div>
        </>
      ),
    },
    {
      key: 'actions',
      header: <span className="visually-hidden">Acciones</span>,
      className: 'w-1 text-nowrap',
      render: (settlement) => (
        <IconButton label={`Ver la liquidación ${settlement.document_number}`} icon={IconEye} onClick={() => setViewing(settlement.id)} />
      ),
    },
  ]

  return (
    <>
      <DataTable
        columns={columns}
        rows={query.data?.items}
        rowKey={(settlement) => settlement.id}
        isLoading={query.isFetching}
        error={query.error}
        onRetry={() => void query.refetch()}
        pagination={query.data?.pagination}
        onPageChange={list.setPage}
        emptyMessage="No hay liquidaciones de tarjeta registradas."
        search={{ value: list.searchInput, onChange: list.setSearchInput, placeholder: 'Número o procesadora…' }}
        toolbar={
          <select
            className="form-select form-select-sm w-auto"
            aria-label="Filtrar por estado de la liquidación"
            value={status}
            onChange={(event) => {
              setStatus(event.target.value)
              list.setPage(1)
            }}
          >
            <option value="">Todos los estados</option>
            {Object.entries(CARD_SETTLEMENT_STATUS).map(([value, { label }]) => (
              <option key={value} value={value}>
                {label}
              </option>
            ))}
          </select>
        }
      />
      <div className="small text-secondary mt-2">
        Una liquidación acredita varios cobros con tarjeta con su comisión y sus retenciones. Los cobros y el saldo de las
        facturas no cambian. Para corregirla, el administrador la anula y se carga de nuevo.
      </div>
      {viewing !== null && <CardSettlementDetailModal id={viewing} onClose={() => setViewing(null)} />}
    </>
  )
}

function CardSettlementDetailModal({ id, onClose }: { id: number; onClose: () => void }) {
  const { can } = useAuth()
  const [cancelling, setCancelling] = useState(false)
  const query = useQuery({ queryKey: ['card-settlements', 'show', id], queryFn: () => cardSettlementsApi.show(id) })
  const settlement = query.data

  const cancel = useApiMutation((input: CancellationInput) => cardSettlementsApi.cancel(id, input), {
    invalidate: INVALIDATE,
    successMessage: 'Liquidación anulada: sus cobros vuelven a estar pendientes.',
    onSuccess: () => setCancelling(false),
  })

  return (
    <Modal open title={settlement ? `Liquidación ${settlement.document_number}` : 'Liquidación'} onClose={onClose} size="xl">
      {query.error ? (
        <ErrorState error={query.error} onRetry={() => void query.refetch()} />
      ) : !settlement ? (
        <LoadingState />
      ) : (
        <>
          <div className="d-flex flex-wrap gap-2 align-items-center mb-3">
            <StatusBadge value={settlement.status.value} map={CARD_SETTLEMENT_STATUS} />
            <ReconciledBadge reconciliation={settlement.reconciliation} />
            {settlement.pending_approval && (
              <span className="small text-secondary">Espera la aprobación de su diferencia (pidió {settlement.pending_approval.requested_by?.name}).</span>
            )}
            {settlement.status.value === 'registered' && !settlement.reconciliation && can('payment-settlements.cancel') && (
              <button type="button" className="btn btn-sm btn-outline-danger ms-auto" onClick={() => setCancelling(true)}>
                <IconBan size={16} className="me-1" aria-hidden="true" />
                Anular
              </button>
            )}
          </div>
          <dl className="row small">
            <dt className="col-sm-3">Procesadora</dt>
            <dd className="col-sm-3">
              {settlement.processor?.name}
              {settlement.processor?.tax_id && <span className="text-secondary"> · {settlement.processor.tax_id}</span>}
            </dd>
            <dt className="col-sm-3">Documento</dt>
            <dd className="col-sm-3">
              {settlement.document_number} · timbrado {settlement.stamp_number} · {formatDate(settlement.document_date)}
            </dd>
            <dt className="col-sm-3">Acreditación</dt>
            <dd className="col-sm-3">
              {formatDate(settlement.credited_on)} · {settlement.bank_account?.name}
            </dd>
            <dt className="col-sm-3">Registró</dt>
            <dd className="col-sm-3">{settlement.created_by?.name}</dd>
            {settlement.notes && (
              <>
                <dt className="col-sm-3">Notas</dt>
                <dd className="col-sm-9">{settlement.notes}</dd>
              </>
            )}
            {settlement.status.value === 'cancelled' && (
              <>
                <dt className="col-sm-3">Anulación</dt>
                <dd className="col-sm-9">
                  {cancellationReasonText(settlement.cancellation_reason, settlement.cancellation_reason_code)}
                  {settlement.cancelled_by && ` · ${settlement.cancelled_by.name}`}
                </dd>
              </>
            )}
          </dl>
          <SettlementLines settlement={settlement} />
          <CardSettlementDocuments settlement={settlement} />
        </>
      )}
      <ConfirmDialog
        open={cancelling}
        title="Anular la liquidación"
        message={
          settlement && (
            <>
              ¿Anular la liquidación <strong>{settlement.document_number}</strong> de {settlement.processor?.name}? Sus{' '}
              {settlement.lines_count} cobro(s) vuelven a estar pendientes de acreditar y el número queda libre para
              cargarla de nuevo.
            </>
          )
        }
        confirmLabel="Anular"
        variant="danger"
        reason={{ withCode: true }}
        isLoading={cancel.isPending}
        error={cancel.error}
        onConfirm={(reason, reasonCode) => cancel.mutate({ reason: reason ?? '', reason_code: reasonCode ?? null })}
        onClose={() => setCancelling(false)}
      />
    </Modal>
  )
}

function SettlementLines({ settlement }: { settlement: CardSettlementDetail }) {
  return (
    <div className="table-responsive mb-3">
      <table className="table table-sm table-vcenter mb-0">
        <thead>
          <tr>
            <th>Factura</th>
            <th>Cobro</th>
            <th className="text-end">Importe</th>
            <th className="text-end">Comisión</th>
            <th className="text-end">Ret. IVA</th>
            <th className="text-end">Ret. IRE</th>
            <th className="text-end">Neto</th>
          </tr>
        </thead>
        <tbody>
          {settlement.lines.map((line) => (
            <tr key={line.id}>
              <td>
                <Link to={`/invoices/${line.payment.invoice_id}`}>{line.payment.invoice_number}</Link>
                {line.payment.customer_name && <div className="small text-secondary">{line.payment.customer_name}</div>}
              </td>
              <td>
                {formatDate(line.payment.payment_date)}
                <div className="small text-secondary">{[line.payment.reference, line.payment.receipt_number].filter(Boolean).join(' · ')}</div>
              </td>
              <td className="text-end text-nowrap">{formatGuarani(line.payment.amount)}</td>
              <td className="text-end text-nowrap">{formatGuarani(line.commission_amount)}</td>
              <td className="text-end text-nowrap">{formatGuarani(line.vat_withholding_amount)}</td>
              <td className="text-end text-nowrap">{formatGuarani(line.income_withholding_amount)}</td>
              <td className="text-end text-nowrap">{formatGuarani(line.net_amount)}</td>
            </tr>
          ))}
        </tbody>
        <tfoot>
          <tr className="fw-bold">
            <td colSpan={2}>Totales</td>
            <td className="text-end text-nowrap">{formatGuarani(settlement.gross_amount)}</td>
            <td className="text-end text-nowrap">{formatGuarani(settlement.commission_amount)}</td>
            <td className="text-end text-nowrap">{formatGuarani(settlement.vat_withholding_amount)}</td>
            <td className="text-end text-nowrap">{formatGuarani(settlement.income_withholding_amount)}</td>
            <td className="text-end text-nowrap">{formatGuarani(settlement.expected_net_amount)}</td>
          </tr>
        </tfoot>
      </table>
      <div className="small text-secondary mt-1">
        Comisión con IVA incluido (IVA de la comisión: {formatGuarani(settlement.commission_vat_amount)}). Acreditado según
        el extracto: {formatGuarani(settlement.credited_amount)}
        {Number(settlement.difference_amount) !== 0 && (
          <span className="text-warning">
            {' '}
            · diferencia {formatGuarani(settlement.difference_amount)}: {settlement.difference_reason}
          </span>
        )}
        .
      </div>
    </div>
  )
}

function fileSize(bytes: number): string {
  return bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1).replace('.', ',')} MB`
}

/**
 * La factura-liquidación adjunta (P-5 y Q-2): se sube después del registro, mientras la liquidación esté vigente. Se
 * baja solo por la API (cada descarga queda en la auditoría); la baja pide motivo y conserva el archivo.
 */
function CardSettlementDocuments({ settlement }: { settlement: CardSettlementDetail }) {
  const { can } = useAuth()
  const [uploading, setUploading] = useState(false)
  const [deleting, setDeleting] = useState<CardSettlementDocument | null>(null)
  const [downloadingId, setDownloadingId] = useState<number | null>(null)
  const editable = settlement.status.value !== 'cancelled' && can('payment-settlements.confirm')

  const remove = useApiMutation((reason: string) => cardSettlementsApi.removeDocument(settlement.id, deleting?.id ?? 0, reason), {
    invalidate: [['card-settlements']],
    successMessage: 'Adjunto dado de baja. El archivo se conserva.',
    onSuccess: () => setDeleting(null),
  })

  const download = async (document: CardSettlementDocument) => {
    setDownloadingId(document.id)
    try {
      await cardSettlementsApi.downloadDocument(settlement.id, document)
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'No se pudo descargar el adjunto.')
    } finally {
      setDownloadingId(null)
    }
  }

  return (
    <div>
      <h4 className="mb-2">Factura-liquidación</h4>
      {settlement.documents.length === 0 && <div className="small text-secondary">Todavía no se adjuntó.</div>}
      {settlement.documents.map((document) => (
        <div key={document.id} className="d-flex align-items-center gap-2 small">
          <IconPaperclip size={14} className="text-secondary flex-shrink-0" aria-hidden="true" />
          <span className="text-break">{document.original_name}</span>
          <span className="text-secondary text-nowrap">
            {fileSize(document.size)}
            {document.uploaded_by && ` · ${document.uploaded_by.name}`}
          </span>
          {document.notes && <span className="text-secondary">· {document.notes}</span>}
          <span className="ms-auto d-flex">
            <IconButton
              label={`Descargar ${document.original_name}`}
              icon={IconFileDownload}
              disabled={downloadingId === document.id}
              onClick={() => void download(document)}
            />
            {editable && (
              <IconButton label={`Dar de baja ${document.original_name}`} icon={IconTrash} variant="danger" onClick={() => setDeleting(document)} />
            )}
          </span>
        </div>
      ))}
      {editable && (
        <button type="button" className="btn btn-sm btn-ghost-primary mt-1" onClick={() => setUploading(true)}>
          <IconPaperclip size={16} className="me-1" aria-hidden="true" />
          Adjuntar factura-liquidación
        </button>
      )}
      {uploading && <UploadModal settlement={settlement} onClose={() => setUploading(false)} />}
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

function UploadModal({ settlement, onClose }: { settlement: CardSettlementDetail; onClose: () => void }) {
  const [file, setFile] = useState<File | null>(null)
  const [notes, setNotes] = useState('')
  const [localError, setLocalError] = useState<string | null>(null)

  const mutation = useApiMutation(() => cardSettlementsApi.uploadDocument(settlement.id, file as File, notes), {
    invalidate: [['card-settlements']],
    successMessage: 'Adjunto subido.',
    onSuccess: onClose,
  })
  const errors = validationErrors(mutation.error)

  const submit = () => {
    // Ayuda de UX: el backend valida el contenido real, la extensión y el tamaño.
    if (!file) return setLocalError('Elija un archivo.')
    if (file.size > CARD_SETTLEMENT_DOCUMENT_MAX_BYTES) return setLocalError('El archivo supera los 10 MB.')
    setLocalError(null)
    mutation.mutate()
  }

  return (
    <FormModal
      title={`Adjuntar factura-liquidación · ${settlement.document_number}`}
      onClose={onClose}
      onSubmit={submit}
      isSubmitting={mutation.isPending}
      submitLabel="Subir"
    >
      <FormField label="Archivo" required hint="PDF, XML, JPG, PNG o WEBP, hasta 10 MB." error={localError ? [localError] : errors?.file}>
        <input
          type="file"
          name="file"
          className="form-control"
          accept={CARD_SETTLEMENT_DOCUMENT_ACCEPT}
          aria-label="Archivo"
          onChange={(event) => setFile(event.target.files?.[0] ?? null)}
        />
      </FormField>
      <TextareaField label="Notas" name="notes" rows={2} maxLength={500} value={notes} onChange={(event) => setNotes(event.target.value)} errors={errors} />
    </FormModal>
  )
}
