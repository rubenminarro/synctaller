import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { SelectField, TextareaField, TextField } from '@/components/ui/FormField'
import { FormModal } from '@/components/ui/FormModal'
import { useAuth } from '@/features/auth/useAuth'
import {
  COLLECTION_CHANNELS,
  COLLECTION_RESULTS,
  EMPTY_COLLECTION_ACTION,
  collectionActionInput,
  collectionsApi,
  type CollectionAction,
  type CollectionActionFormValues,
  type CollectionChannel,
  type CollectionResult,
} from '@/features/collections/api'
import { invoicesApi } from '@/features/invoices/api'
import { formatDate, formatGuarani, todayInput } from '@/lib/format'
import { nullIfEmpty, toInput } from '@/lib/forms'
import { useApiMutation } from '@/lib/useApiMutation'
import { validationErrors } from '@/services/api'

/** Selector de responsable: vacío = quien registra o el actual (regla 12). La lista es solo ayuda: la API la valida. */
function AssigneeField({ value, onChange, errors, emptyLabel }: { value: string; onChange: (value: string) => void; errors: ReturnType<typeof validationErrors>; emptyLabel: string }) {
  const assignees = useQuery({ queryKey: ['collection-actions', 'assignees'], queryFn: collectionsApi.assignees, staleTime: 5 * 60_000 })

  return (
    <SelectField label="Responsable del seguimiento" name="assigned_to" value={value} onChange={(event) => onChange(event.target.value)} errors={errors}>
      <option value="">{emptyLabel}</option>
      {(assignees.data ?? []).map((user) => (
        <option key={user.id} value={user.id}>
          {user.name}
        </option>
      ))}
    </SelectField>
  )
}

/**
 * Alta de una gestión de cobranza (COB-06, reglas 7 a 12). Los campos de la promesa aparecen con el resultado "Promesa
 * de pago"; el responsable, con un próximo contacto. Registrarla cierra los seguimientos pendientes del cliente.
 * `contacts` (ASE-02, regla 9): nombres que se sugieren para "Persona contactada"; se guarda el texto.
 */
export function RegisterCollectionActionModal({ client, contacts, onClose }: { client: { id: number; name: string }; contacts?: string[]; onClose: () => void }) {
  const { can } = useAuth()
  const [values, setValues] = useState<CollectionActionFormValues>(EMPTY_COLLECTION_ACTION)
  const set = <K extends keyof CollectionActionFormValues>(field: K, value: CollectionActionFormValues[K]) => setValues((current) => ({ ...current, [field]: value }))

  const invoiceParams = { client_id: client.id, status: 'issued', per_page: 100 }
  const invoices = useQuery({
    queryKey: ['invoices', 'list', invoiceParams],
    queryFn: () => invoicesApi.list(invoiceParams),
    enabled: can('invoices.index'),
  })

  const mutation = useApiMutation(() => collectionsApi.create(collectionActionInput(client.id, values)), {
    invalidate: [['collection-actions']],
    successMessage: 'Gestión registrada.',
    onSuccess: onClose,
  })
  const errors = validationErrors(mutation.error)
  const promise = values.result === 'promise'

  return (
    <FormModal title={`Registrar gestión · ${client.name}`} onClose={onClose} onSubmit={() => mutation.mutate()} isSubmitting={mutation.isPending} submitLabel="Registrar" size="lg">
      <div className="row">
        <div className="col-md-6">
          <SelectField label="Canal" name="channel" required value={values.channel} onChange={(event) => set('channel', event.target.value as CollectionChannel)} errors={errors}>
            {Object.entries(COLLECTION_CHANNELS).map(([value, label]) => (
              <option key={value} value={value}>
                {label}
              </option>
            ))}
          </SelectField>
        </div>
        <div className="col-md-6">
          <SelectField label="Resultado" name="result" required value={values.result} onChange={(event) => set('result', event.target.value as CollectionResult)} errors={errors}>
            {Object.entries(COLLECTION_RESULTS).map(([value, label]) => (
              <option key={value} value={value}>
                {label}
              </option>
            ))}
          </SelectField>
        </div>
        <div className="col-md-6">
          <TextField
            label="Fecha y hora del contacto"
            name="contacted_at"
            type="datetime-local"
            value={values.contacted_at}
            max={`${todayInput()}T23:59`}
            onChange={(event) => set('contacted_at', event.target.value)}
            errors={errors}
            hint="Vacía: ahora."
          />
        </div>
        <div className="col-md-6">
          <TextField label="Persona contactada" name="contact_name" maxLength={120} value={values.contact_name} onChange={(event) => set('contact_name', event.target.value)} errors={errors} list={contacts?.length ? 'collection-contact-suggestions' : undefined} />
          {contacts && contacts.length > 0 && (
            <datalist id="collection-contact-suggestions">
              {contacts.map((name) => (
                <option key={name} value={name} />
              ))}
            </datalist>
          )}
        </div>
        {can('invoices.index') && (
          <div className="col-12">
            <SelectField label="Factura" name="invoice_id" value={values.invoice_id} onChange={(event) => set('invoice_id', event.target.value)} errors={errors} hint="Sin factura, la gestión es por la deuda total del cliente.">
              <option value="">Deuda total del cliente</option>
              {(invoices.data?.items ?? []).map((invoice) => (
                <option key={invoice.id} value={invoice.id}>
                  {invoice.number} · saldo {formatGuarani(invoice.balance)}
                  {invoice.due_date ? ` · vence ${formatDate(invoice.due_date)}` : ''}
                </option>
              ))}
            </SelectField>
          </div>
        )}
        {promise && (
          <>
            <div className="col-md-6">
              <TextField
                label="Importe prometido (Gs.)"
                name="promised_amount"
                required
                type="number"
                inputMode="numeric"
                min={1}
                step={1}
                value={values.promised_amount}
                onChange={(event) => set('promised_amount', event.target.value)}
                errors={errors}
              />
            </div>
            <div className="col-md-6">
              <TextField label="Fecha prometida" name="promised_date" required type="date" min={todayInput()} value={values.promised_date} onChange={(event) => set('promised_date', event.target.value)} errors={errors} />
            </div>
          </>
        )}
        <div className="col-12">
          <TextareaField label="Notas" name="notes" rows={3} maxLength={5000} value={values.notes} onChange={(event) => set('notes', event.target.value)} errors={errors} />
        </div>
        <div className="col-md-6">
          <TextField
            label="Próximo contacto"
            name="next_contact_date"
            type="date"
            min={todayInput()}
            value={values.next_contact_date}
            onChange={(event) => set('next_contact_date', event.target.value)}
            errors={errors}
            hint="Con fecha, el responsable recibe un aviso ese día."
          />
        </div>
        {values.next_contact_date && (
          <div className="col-md-6">
            <AssigneeField value={values.assigned_to} onChange={(value) => set('assigned_to', value)} errors={errors} emptyLabel="Yo" />
          </div>
        )}
      </div>
    </FormModal>
  )
}

/**
 * Edición (regla 15): notas, persona contactada y seguimiento. Lo registrado en el contacto no cambia; un seguimiento
 * hecho no cambia de fecha ni de responsable.
 */
export function EditCollectionActionModal({ action, onClose }: { action: CollectionAction; onClose: () => void }) {
  const done = action.follow_up_status?.value === 'done'
  const [contactName, setContactName] = useState(toInput(action.contact_name))
  const [notes, setNotes] = useState(toInput(action.notes))
  const [nextContact, setNextContact] = useState(toInput(action.next_contact_date))
  const [assignee, setAssignee] = useState(toInput(action.assigned_to?.id))

  const mutation = useApiMutation(
    () =>
      collectionsApi.update(action.id, {
        contact_name: nullIfEmpty(contactName),
        notes: nullIfEmpty(notes),
        ...(done
          ? {}
          : {
              next_contact_date: nextContact || null,
              ...(nextContact ? { assigned_to: assignee ? Number(assignee) : null } : {}),
            }),
      }),
    { invalidate: [['collection-actions']], successMessage: 'Gestión actualizada.', onSuccess: onClose },
  )
  const errors = validationErrors(mutation.error)

  return (
    <FormModal title={`Gestión · ${action.client.display_name}`} onClose={onClose} onSubmit={() => mutation.mutate()} isSubmitting={mutation.isPending}>
      <p className="text-secondary small">
        {formatDate(action.contacted_at)} · {action.channel.label} · {action.result.label}. Lo registrado en el contacto no se modifica: si fue un error,
        registre otra gestión.
      </p>
      <TextField label="Persona contactada" name="contact_name" maxLength={120} value={contactName} onChange={(event) => setContactName(event.target.value)} errors={errors} />
      <TextareaField label="Notas" name="notes" rows={3} maxLength={5000} value={notes} onChange={(event) => setNotes(event.target.value)} errors={errors} />
      {done ? (
        <div className="alert alert-secondary mb-0">El seguimiento ya está hecho. Para seguir el caso, registre otra gestión.</div>
      ) : (
        <>
          <TextField
            label="Próximo contacto"
            name="next_contact_date"
            type="date"
            min={todayInput()}
            value={nextContact}
            onChange={(event) => setNextContact(event.target.value)}
            errors={errors}
            hint="Vacío: sin seguimiento."
          />
          {nextContact && <AssigneeField value={assignee} onChange={setAssignee} errors={errors} emptyLabel="El actual o, si no hay, yo" />}
        </>
      )}
    </FormModal>
  )
}
