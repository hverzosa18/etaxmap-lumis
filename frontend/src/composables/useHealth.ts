import { useQuery } from '@tanstack/vue-query'
import { fetchHealth } from '@/lib/api'

/** Backend health, refreshed every minute. Shown in the module bar. */
export function useHealth() {
  return useQuery({
    queryKey: ['health'],
    queryFn: fetchHealth,
    refetchInterval: 60_000,
    retry: 1,
  })
}
