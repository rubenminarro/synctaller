import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { IconPlus, IconReportAnalytics } from '@tabler/icons-react'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { FormModal } from '@/components/ui/FormModal'
import { SelectField, TextareaField, TextField } from '@/components/ui/FormField'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { StatusBadge } from '@/components/ui/StatusBadge'
import { useAuth } from '@/features/auth/useAuth'
import { bankAccountsApi } from '@/features/bank-accounts/api'
import {
  BANK_RECONCILIATION_STATUS,
  RECONCILIATION_INVALIDATE,
  bankReconciliationsApi,
  type BankReconciliation,
  type ReconciliationInput,
} from '@/features/reconciliation/api'
import { formatDate, formatGuarani } from '@/lib/format'
import { nullIfEmpty } from '@/lib/forms'
import { useApiMutation } from '@/lib/useApiMutation'
import { useListParams } from '@/lib/useListParams'
import { validationErrors } from '@/services/api'

/**
 * Conciliaciones bancarias (CON-04): el historial, por cuenta y período del extracto. Abrir una lleva a su detalle, donde
 * se puntean los movimientos.
 */
export function BankReconciliationsPage() {
  const { can } = useAuth()
  const navigate = useNavigate()
  const list = useListParams()
  const [accountId, setAccountId] = useState('')
  const [status, setStatus] = useState('')
  const [creating, setCreating] = useState(false)

  const accounts = useQuery({ queryKey: ['bank-accounts', 'options', 'all'], queryFn: () => bankAccountsApi.list({ per_page: 100 }) })
  const params = { ...list.params, bank_account_id: accountId, status }
  const query = useQuery({
    queryKey: ['bank-reconciliations', 'list', params],
    queryFn: () => bankReconciliationsApi.list(params),
    placeholderData: keepPreviousData,
  })

  const columns: Column<BankReconciliation>[] = [
    {
      key: 'account',
      header: 'Cuenta',
      render: (reconciliation) => (
        <>
          <Link to={`/bank-reconciliations/${reconciliation.id}`} onClick={(event) => event.stopPropagation()}>
            {reconciliation.bank_account?.name}
          </Link>
          <div className="small text-secondary">
            {reconciliation.bank_account?.bank_name} · {reconciliation.bank_account?.account_number}
          </div>
        </>
      ),
    },
    {
      key: 'period',
      header: 'Período',
      className: 'text-nowrap',
      render: (reconciliation) => (
        <>
          <div>
            {formatDate(reconciliation.period_start)} al {formatDate(reconciliation.period_end)}
          </div>
          {reconciliation.statement_reference && <div className="small text-secondary">{reconciliation.statement_reference}</div>}
        </>
      ),
    },
    { key: 'status', header: 'Estado', render: (reconciliation) => <StatusBadge value={reconciliation.status.value} map={BANK_RECONCILIATION_STATUS} /> },
    {
      key: 'reconciled',
      header: 'Conciliado',
      className: 'text-end text-nowrap',
      render: (reconciliation) => (
        <>
          <div>{formatGuarani(reconciliation.totals.reconciled_amount)}</div>
          <div className="small text-secondary">{reconciliation.totals.reconciled_count} movimiento(s)</div>
        </>
      ),
    },
    {
      key: 'unreconciled',
      header: 'Sin conciliar',
      className: 'text-end text-nowrap',
      render: (reconciliation) => (
        <>
          <div>{formatGuarani(reconciliation.totals.unreconciled_amount)}</div>
          <div className="small text-secondary">{reconciliation.totals.unreconciled_count} movimiento(s)</div>
        </>
      ),
    },
    {
      key: 'closed',
      header: 'Cerró',
      render: (reconciliation) =>
        reconciliation.closed_at ? (
          <>
            <div>{reconciliation.closed_by?.name}</div>
            <div className="small text-secondary">{formatDate(reconciliation.closed_at)}</div>
          </>
        ) : (
          <span className="text-secondary">—</span>
        ),
    },
  ]

  return (
    <>
      <PageHeader
        pretitle="Caja"
        title="Conciliaciones bancarias"
        actions={
          <div className="d-flex flex-wrap gap-2">
            {can('reports.settlements') && (
              <Link to="/reports?report=settlements&view=pending" className="btn btn-outline-primary">
                <IconReportAnalytics size={18} className="me-1" aria-hidden="true" />
                Ver reporte
              </Link>
            )}
            {can('bank-reconciliations.store') && (
              <button type="button" className="btn btn-primary" onClick={() => setCreating(true)}>
                <IconPlus size={18} className="me-1" aria-hidden="true" />
                Nueva conciliación
              </button>
            )}
          </div>
        }
      />
      <PageBody>
        <DataTable
          columns={columns}
          rows={query.data?.items}
          rowKey={(reconciliation) => reconciliation.id}
          isLoading={query.isFetching}
          error={query.error}
          onRetry={() => void query.refetch()}
          pagination={query.data?.pagination}
          onPageChange={list.setPage}
          emptyMessage="No hay conciliaciones registradas."
          onRowClick={(reconciliation) => navigate(`/bank-reconciliations/${reconciliation.id}`)}
          toolbar={
            <div className="d-flex gap-2">
              <select
                className="form-select form-select-sm w-auto"
                aria-label="Filtrar por cuenta"
                value={accountId}
                onChange={(event) => {
                  setAccountId(event.target.value)
                  list.setPage(1)
                }}
              >
                <option value="">Todas las cuentas</option>
                {accounts.data?.items.map((account) => (
                  <option key={account.id} value={account.id}>
                    {account.name}
                  </option>
                ))}
              </select>
              <select
                className="form-select form-select-sm w-auto"
                aria-label="Filtrar por estado"
                value={status}
                onChange={(event) => {
                  setStatus(event.target.value)
                  list.setPage(1)
                }}
              >
                <option value="">Todos los estados</option>
                {Object.entries(BANK_RECONCILIATION_STATUS).map(([value, { label }]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
              </select>
            </div>
          }
        />
        <div className="small text-secondary mt-2">
          Una conciliación compara, cuenta por cuenta, el dinero que el sistema registra como acreditado con el extracto del
          banco. Compara entradas: el sistema no lleva el saldo de las cuentas. No cambia cobros, acreditaciones ni saldos.
        </div>
      </PageBody>
      {creating && (
        <ReconciliationFormModal
          onClose={() => setCreating(false)}
          onCreated={(id) => {
            setCreating(false)
            navigate(`/bank-reconciliations/${id}`)
          }}
        />
      )}
    </>
  )
}

/**
 * Abrir una conciliación (`reconciliation` nulo) o cambiar el período, la referencia y las notas de una abierta.
 */
export function ReconciliationFormModal({
  reconciliation,
  onClose,
  onCreated,
}: {
  reconciliation?: BankReconciliation
  onClose: () => void
  onCreated?: (id: number) => void
}) {
  const [values, setValues] = useState({
    bank_account_id: reconciliation?.bank_account?.id ? String(reconciliation.bank_account.id) : '',
    period_start: reconciliation?.period_start ?? '',
    period_end: reconciliation?.period_end ?? '',
    statement_reference: reconciliation?.statement_reference ?? '',
    notes: reconciliation?.notes ?? '',
  })
  // Cuentas activas e inactivas: también se concilia el pasado de una cuenta desactivada.
  const accounts = useQuery({ queryKey: ['bank-accounts', 'options', 'all'], queryFn: () => bankAccountsApi.list({ per_page: 100 }), enabled: !reconciliation })

  const body: ReconciliationInput = {
    bank_account_id: values.bank_account_id ? Number(values.bank_account_id) : null,
    period_start: values.period_start,
    period_end: values.period_end,
    statement_reference: nullIfEmpty(values.statement_reference),
    notes: nullIfEmpty(values.notes),
  }

  const mutation = useApiMutation(
    () =>
      reconciliation
        ? bankReconciliationsApi.update(reconciliation.id, {
            period_start: body.period_start,
            period_end: body.period_end,
            statement_reference: body.statement_reference,
            notes: body.notes,
          })
        : bankReconciliationsApi.create(body),
    {
      invalidate: RECONCILIATION_INVALIDATE,
      successMessage: reconciliation ? 'Conciliación actualizada.' : 'Conciliación abierta: marque los movimientos que encuentre en el extracto.',
      onSuccess: (detail) => (reconciliation ? onClose() : onCreated?.(detail.id)),
    }
  )
  const errors = validationErrors(mutation.error)
  const set = (field: keyof typeof values) => (event: { target: { value: string } }) => setValues({ ...values, [field]: event.target.value })

  return (
    <FormModal
      title={reconciliation ? 'Editar la conciliación' : 'Nueva conciliación'}
      onClose={onClose}
      onSubmit={() => mutation.mutate()}
      isSubmitting={mutation.isPending}
      submitLabel={reconciliation ? 'Guardar' : 'Abrir'}
    >
      {!reconciliation && (
        <SelectField label="Cuenta" name="bank_account_id" required value={values.bank_account_id} onChange={set('bank_account_id')} errors={errors}>
          <option value="">Elegir…</option>
          {accounts.data?.items.map((account) => (
            <option key={account.id} value={account.id}>
              {account.name} · {account.bank_name}
              {account.is_active ? '' : ' (inactiva)'}
            </option>
          ))}
        </SelectField>
      )}
      <div className="row">
        <div className="col-sm-6">
          <TextField label="Desde" name="period_start" type="date" required value={values.period_start} onChange={set('period_start')} errors={errors} />
        </div>
        <div className="col-sm-6">
          <TextField
            label="Hasta"
            name="period_end"
            type="date"
            required
            hint="Las fechas del extracto."
            value={values.period_end}
            onChange={set('period_end')}
            errors={errors}
          />
        </div>
      </div>
      <TextField
        label="Referencia del extracto"
        name="statement_reference"
        maxLength={100}
        hint="Número u hoja del extracto (opcional)."
        value={values.statement_reference}
        onChange={set('statement_reference')}
        errors={errors}
      />
      <TextareaField label="Notas" name="notes" rows={2} maxLength={1000} value={values.notes} onChange={set('notes')} errors={errors} />
    </FormModal>
  )
}
