import type { CardProcessorInput } from '@/features/card-processors/api'
import { nullIfEmpty } from '@/lib/forms'

export interface CardProcessorForm {
  name: string
  taxId: string
  isActive: boolean
  notes: string
}

/** Cuerpo del alta o la edición (CON-02b): textos recortados y los opcionales vacíos en `null` (al editar, se vacían). */
export function cardProcessorInput(form: CardProcessorForm): CardProcessorInput {
  return {
    name: form.name.trim(),
    tax_id: nullIfEmpty(form.taxId),
    is_active: form.isActive,
    notes: nullIfEmpty(form.notes),
  }
}
