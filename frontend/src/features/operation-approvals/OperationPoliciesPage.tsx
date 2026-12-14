import { useState, type FormEvent } from 'react'
import { useQuery } from '@tanstack/react-query'
import { PageBody, PageHeader } from '@/components/ui/Page'
import { ErrorState, LoadingState } from '@/components/ui/States'
import { useAuth } from '@/features/auth/useAuth'
import {
  APPROVAL_MODES,
  operationPoliciesApi,
  type ApprovalMode,
  type OperationPolicy,
  type OperationPolicyInput,
} from '@/features/operation-approvals/api'
import { formatDateTime } from '@/lib/format'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

/**
 * Autorizaciones (SEG-04, historial 2.156): por operación, si se ejecuta al momento (`none`, por defecto) o espera la
 * aprobación de otro usuario. Los umbrales son opcionales: con alguno cargado, se pide aprobación si el documento
 * alcanza uno de ellos.
 */
export function OperationPoliciesPage() {
  const query = useQuery({ queryKey: ['operation-policies'], queryFn: operationPoliciesApi.list })

  return (
    <>
      <PageHeader pretitle="Configuración" title="Autorizaciones" />
      <PageBody>
        <div className="row row-cards">
          <div className="col-lg-10">
            <div className="card">
              <div className="card-header">
                <div>
                  <h3 className="card-title">Aprobación de otro usuario</h3>
                  <p className="card-subtitle">
                    Con «Aprobación de otro usuario», la anulación queda pendiente hasta que la apruebe alguien distinto de quien la
                    pidió, desde Caja › Aprobaciones. Sin montos ni días, se pide siempre; con alguno cargado, solo cuando el
                    documento lo alcanza (basta con uno). Hace falta que al menos dos usuarios puedan aprobar.
                  </p>
                </div>
              </div>
              {query.data ? (
                <div className="list-group list-group-flush">
                  {query.data.map((policy) => (
                    <PolicyRow key={policy.operation.value} policy={policy} />
                  ))}
                </div>
              ) : query.error ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
              ) : (
                <LoadingState />
              )}
            </div>
          </div>
        </div>
      </PageBody>
    </>
  )
}

function PolicyRow({ policy }: { policy: OperationPolicy }) {
  const { can } = useAuth()
  const [mode, setMode] = useState<ApprovalMode>(policy.mode.value)
  const [minAmount, setMinAmount] = useState(policy.min_amount ? String(Math.round(Number(policy.min_amount))) : '')
  const [minAgeDays, setMinAgeDays] = useState(policy.min_age_days ? String(policy.min_age_days) : '')
  const save = useApiMutation((input: OperationPolicyInput) => operationPoliciesApi.update(policy.operation.value, input), {
    invalidate: [['operation-policies']],
    successMessage: 'Autorización guardada.',
  })
  const errors = validationErrors(save.error)
  const id = `policy-${policy.operation.value}`
  const editable = policy.available && can('operation-policies.update')

  const submit = (event: FormEvent) => {
    event.preventDefault()
    save.mutate({
      mode,
      min_amount: minAmount.trim() === '' ? null : Number(minAmount),
      min_age_days: minAgeDays.trim() === '' ? null : Number(minAgeDays),
    })
  }

  if (!policy.available) {
    return (
      <div className="list-group-item">
        <div className="d-flex align-items-center">
          <div className="me-auto text-secondary">{policy.operation.label}</div>
          <span className="badge bg-secondary-lt">Disponible con la Fase 2</span>
        </div>
      </div>
    )
  }

  return (
    <form className="list-group-item" onSubmit={submit} noValidate>
      <div className="row g-2 align-items-end">
        <div className="col-12 col-md-4">
          <div className="fw-medium">{policy.operation.label}</div>
          <div className="small text-secondary">
            {policy.approvers_count} {policy.approvers_count === 1 ? 'usuario puede' : 'usuarios pueden'} aprobarla
            {policy.updated_by && ` · cambiada por ${policy.updated_by.name} el ${formatDateTime(policy.updated_at)}`}
          </div>
        </div>
        <div className="col-12 col-sm-4 col-md-3">
          <label className="form-label small" htmlFor={`${id}-mode`}>
            Aprobación
          </label>
          <select
            id={`${id}-mode`}
            className={`form-select form-select-sm ${errors.mode ? 'is-invalid' : ''}`}
            value={mode}
            onChange={(event) => setMode(event.target.value as ApprovalMode)}
            disabled={!editable}
          >
            {Object.entries(APPROVAL_MODES).map(([value, label]) => (
              <option key={value} value={value}>
                {label}
              </option>
            ))}
          </select>
          {errors.mode && <div className="invalid-feedback">{errors.mode}</div>}
        </div>
        <div className="col-6 col-sm-3 col-md-2">
          <label className="form-label small" htmlFor={`${id}-amount`}>
            Desde Gs.
          </label>
          <input
            id={`${id}-amount`}
            type="number"
            min={1}
            step={1}
            inputMode="numeric"
            className={`form-control form-control-sm ${errors.min_amount ? 'is-invalid' : ''}`}
            placeholder="Siempre"
            value={minAmount}
            onChange={(event) => setMinAmount(event.target.value)}
            disabled={!editable}
          />
          {errors.min_amount && <div className="invalid-feedback">{errors.min_amount}</div>}
        </div>
        <div className="col-6 col-sm-3 col-md-2">
          <label className="form-label small" htmlFor={`${id}-days`}>
            Desde días
          </label>
          <input
            id={`${id}-days`}
            type="number"
            min={1}
            step={1}
            inputMode="numeric"
            className={`form-control form-control-sm ${errors.min_age_days ? 'is-invalid' : ''}`}
            placeholder="Siempre"
            value={minAgeDays}
            onChange={(event) => setMinAgeDays(event.target.value)}
            disabled={!editable}
          />
          {errors.min_age_days && <div className="invalid-feedback">{errors.min_age_days}</div>}
        </div>
        {editable && (
          <div className="col-12 col-md-1 text-end">
            <button type="submit" className="btn btn-sm btn-primary" disabled={save.isPending}>
              Guardar
            </button>
          </div>
        )}
      </div>
      {policy.operation.value === 'invoice_cancel' && (
        <div className="small text-secondary mt-1">
          Una factura solo se anula en su mes de emisión: una antigüedad de más de 30 días no tiene efecto.
        </div>
      )}
    </form>
  )
}
