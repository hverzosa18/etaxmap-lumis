import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import {
  deleteLguLogo,
  fetchLgu,
  updateLguConfig,
  updateLguProfile,
  uploadLguLogo,
  type ApiLguDetail,
} from '@/lib/api'
import { useSessionStore } from '@/stores/session'

/** The signed-in user's LGU with its configuration, and the actions that change it. */
export function useLgu() {
  const queryClient = useQueryClient()
  const session = useSessionStore()
  const query = useQuery({ queryKey: ['lgu'], queryFn: fetchLgu, staleTime: 60_000 })

  const onSaved = (lgu: ApiLguDetail) => {
    queryClient.setQueryData(['lgu'], lgu)
    // The header shows the office and logo from the session.
    session.load(true)
  }

  return {
    lgu: query.data,
    isLoading: query.isLoading,
    isError: query.isError,
    saveProfile: useMutation({ mutationFn: updateLguProfile, onSuccess: onSaved }),
    saveConfig: useMutation({ mutationFn: updateLguConfig, onSuccess: onSaved }),
    uploadLogo: useMutation({ mutationFn: uploadLguLogo, onSuccess: onSaved }),
    deleteLogo: useMutation({ mutationFn: deleteLguLogo, onSuccess: onSaved }),
  }
}
