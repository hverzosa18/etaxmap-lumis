import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { LguProfile } from '@/data/reference'

export type Role =
  | 'System Admin'
  | 'Assessor'
  | 'Appraiser'
  | 'Tax Mapper'
  | 'Encoder'
  | 'Treasurer'
  | 'Viewer'
  | 'Field Staff'

export interface SessionUser {
  name: string
  username: string
  /** Null until roles come from the API (plan Day 7). */
  role: Role | null
}

const KEY = 'etaxmap.session'

/**
 * Signed-in user and their LGU.
 * Placeholder until Sanctum login lands (plan Day 7 API, Day 10 UI): signIn() accepts any
 * username and keeps it in sessionStorage. The LGU profile stays empty until it is loaded
 * from the API (plan Days 6 and 11).
 */
export const useSessionStore = defineStore('session', () => {
  const user = ref<SessionUser | null>(JSON.parse(sessionStorage.getItem(KEY) ?? 'null'))
  const lgu = ref<LguProfile>({
    name: null,
    province: null,
    region: null,
    psgc: null,
    office: null,
    smv: null,
    fiscalYear: new Date().getFullYear(),
  })

  const isSignedIn = computed(() => user.value !== null)
  const lguName = computed(() => lgu.value.name ?? 'LGU not yet configured')
  const lguInitials = computed(() =>
    (lgu.value.name ?? 'eTaxMap')
      .replace(/^(Municipality|City|Province) of /i, '')
      .split(/\s+/)
      .map((w) => w[0])
      .join('')
      .slice(0, 2)
      .toUpperCase(),
  )
  const initials = computed(() =>
    (user.value?.name ?? '')
      .split(/\s+/)
      .map((w) => w[0])
      .join('')
      .slice(0, 2)
      .toUpperCase(),
  )

  function signIn(username: string) {
    user.value = { name: username, username, role: null }
    sessionStorage.setItem(KEY, JSON.stringify(user.value))
  }

  function signOut() {
    user.value = null
    sessionStorage.removeItem(KEY)
  }

  return { user, lgu, lguName, lguInitials, isSignedIn, initials, signIn, signOut }
})
