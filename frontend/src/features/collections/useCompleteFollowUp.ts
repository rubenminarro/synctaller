import { collectionsApi } from '@/features/collections/api'
import { useApiMutation } from '@/lib/useApiMutation'

/** Marca hecho el seguimiento pendiente de una gestión (regla 13). */
export function useCompleteFollowUp() {
  return useApiMutation((id: number) => collectionsApi.update(id, { follow_up_done: true }), {
    invalidate: [['collection-actions']],
    successMessage: 'Seguimiento marcado como hecho.',
  })
}
