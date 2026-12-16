import { useQuery } from '@tanstack/react-query'
import { cashSessionsApi } from '@/features/cash-sessions/api'

/** Las cajas abiertas que el usuario puede operar (`GET cash-sessions/current`) y si el taller exige una (D-07a). */
export function useCurrentCashSessions() {
  return useQuery({ queryKey: ['cash-sessions', 'current'], queryFn: cashSessionsApi.current })
}
