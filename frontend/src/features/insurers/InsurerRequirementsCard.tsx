import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { IconPencil, IconPlus, IconTrash } from '@tabler/icons-react'
import { DataTable, type Column } from '@/components/ui/DataTable'
import { DeleteDialog } from '@/components/ui/DeleteDialog'
import { FormModal } from '@/components/ui/FormModal'
import { SelectField, SwitchField, TextareaField, TextField } from '@/components/ui/FormField'
import { IconButton } from '@/components/ui/IconButton'
import { useAuth } from '@/features/auth/useAuth'
import { CLAIM_STAGES, type ClaimStageValue } from '@/features/claims/stages'
import { insurersApi, requirementInput, type Insurer, type InsurerRequirement } from '@/features/insurers/api'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

/** Etapas que admite un requisito: el catálogo de SIN-02 sin "Otra" (SIN-03, regla 12). */
const REQUIREMENT_STAGES = (Object.keys(CLAIM_STAGES) as ClaimStageValue[]).filter((stage) => stage !== 'other')

/**
 * Requisitos de la aseguradora (SIN-03, reglas 12 y 13): lo que pide para tramitar un siniestro, como lista de control
 * informativa. Uno ya marcado en algún siniestro no se elimina: se desactiva.
 */
export function InsurerRequirementsCard({ insurer }: { insurer: Insurer }) {
  const { can } = useAuth()
  const [editing, setEditing] = useState<InsurerRequirement | 'new' | null>(null)
  const [deleting, setDeleting] = useState<InsurerRequirement | null>(null)
  const canEdit = can('insurer-requirements.update')
  const canDelete = can('insurer-requirements.destroy')

  const query = useQuery({
    queryKey: ['insurers', insurer.id, 'requirements'],
    queryFn: () => insurersApi.requirements(insurer.id),
    enabled: can('insurer-requirements.index'),
  })

  if (!can('insurer-requirements.index')) return null

  const columns: Column<InsurerRequirement>[] = [
    {
      key: 'name',
      header: 'Requisito',
      render: (requirement) => (
        <>
          {requirement.name}
          {!requirement.is_active && <span className="badge bg-secondary-lt ms-2">Inactivo</span>}
          {requirement.description && <div className="small text-secondary">{requirement.description}</div>}
        </>
      ),
    },
    { key: 'stage', header: 'Etapa', render: (requirement) => requirement.stage?.label ?? <span className="text-secondary">Cualquiera</span> },
    ...(canEdit || canDelete
      ? [
          {
            key: 'actions',
            header: <span className="visually-hidden">Acciones</span>,
            className: 'w-1 text-nowrap',
            render: (requirement: InsurerRequirement) => (
              <>
                {canEdit && <IconButton label={`Editar ${requirement.name}`} icon={IconPencil} onClick={() => setEditing(requirement)} />}
                {canDelete && !requirement.in_use && (
                  <IconButton label={`Eliminar ${requirement.name}`} icon={IconTrash} variant="danger" onClick={() => setDeleting(requirement)} />
                )}
              </>
            ),
          },
        ]
      : []),
  ]

  return (
    <div className="mt-3">
      <DataTable
        title="Requisitos para los siniestros"
        columns={columns}
        rows={query.data ?? []}
        rowKey={(requirement) => requirement.id}
        isLoading={query.isLoading}
        emptyMessage="Sin requisitos cargados. Son solo una lista de control: nunca bloquean el trámite."
        toolbar={
          can('insurer-requirements.store') && (
            <button type="button" className="btn btn-sm btn-primary" onClick={() => setEditing('new')}>
              <IconPlus size={16} className="me-1" aria-hidden="true" />
              Agregar requisito
            </button>
          )
        }
      />
      {editing && <RequirementModal insurer={insurer} requirement={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
      {deleting && (
        <DeleteDialog
          title="Eliminar requisito"
          message={
            <>
              ¿Eliminar <strong>{deleting.name}</strong>?
            </>
          }
          onDelete={() => insurersApi.removeRequirement(insurer.id, deleting.id)}
          invalidate={[['insurers', insurer.id, 'requirements']]}
          successMessage="Requisito eliminado."
          onClose={() => setDeleting(null)}
        />
      )}
    </div>
  )
}

function RequirementModal({ insurer, requirement, onClose }: { insurer: Insurer; requirement: InsurerRequirement | null; onClose: () => void }) {
  const [values, setValues] = useState({
    name: requirement?.name ?? '',
    description: requirement?.description ?? '',
    stage: (requirement?.stage?.value ?? '') as ClaimStageValue | '',
    is_active: requirement?.is_active ?? true,
  })
  const set = <K extends keyof typeof values>(key: K, value: (typeof values)[K]) => setValues((current) => ({ ...current, [key]: value }))

  const mutation = useApiMutation(
    () =>
      requirement
        ? insurersApi.updateRequirement(insurer.id, requirement.id, requirementInput(values))
        : insurersApi.createRequirement(insurer.id, requirementInput(values)),
    {
      invalidate: [['insurers', insurer.id, 'requirements']],
      successMessage: requirement ? 'Requisito actualizado.' : 'Requisito agregado.',
      onSuccess: onClose,
    },
  )
  const errors = validationErrors(mutation.error)

  return (
    <FormModal title={requirement ? 'Editar requisito' : 'Nuevo requisito'} onClose={onClose} onSubmit={() => mutation.mutate()} isSubmitting={mutation.isPending}>
      <TextField label="Nombre" name="name" required autoFocus maxLength={150} value={values.name} onChange={(event) => set('name', event.target.value)} errors={errors} />
      <TextareaField
        label="Descripción"
        name="description"
        rows={2}
        maxLength={500}
        value={values.description}
        onChange={(event) => set('description', event.target.value)}
        errors={errors}
      />
      <SelectField
        label="Etapa"
        name="stage"
        value={values.stage}
        onChange={(event) => set('stage', event.target.value as ClaimStageValue | '')}
        errors={errors}
        hint="Agrupa la lista del siniestro; los de la etapa abierta se muestran primero."
      >
        <option value="">Cualquiera</option>
        {REQUIREMENT_STAGES.map((stage) => (
          <option key={stage} value={stage}>
            {CLAIM_STAGES[stage].label}
          </option>
        ))}
      </SelectField>
      <SwitchField
        label="Activo"
        name="is_active"
        checked={values.is_active}
        onChange={(checked) => set('is_active', checked)}
        errors={errors}
        hint="Inactivo: deja de aparecer en los siniestros donde no se marcó."
      />
    </FormModal>
  )
}
