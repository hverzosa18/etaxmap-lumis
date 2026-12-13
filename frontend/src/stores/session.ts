import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { LguProfile } from '@/data/reference'
import { fetchMe, login, logout, type ApiUser } from '@/lib/api'

export interface SessionUser {
  id: number
  name: string
  username: string
  isSuperAdmin: boolean
  /** Role key in the user's LGU, e.g. system_admin. */
  role: string | null
  /** Role as shown to people, e.g. System Admin. */
  roleLabel: string | null
  /** Permission names held in the user's LGU (all of them for a super admin). */
  permissions: string[]
}

const emptyLgu = (): LguProfile => ({
  name: null,
  type: null,
  province: null,
  region: null,
  psgc: null,
  office: null,
  smv: null,
  logoUrl: null,
  fiscalYear: new Date().getFullYear(),
})

/**
 * The signed-in user and their LGU, from the Laravel session (Sanctum SPA auth).
 * load() runs once before the first route; signIn() and signOut() call the API.
 */
export const useSessionStore = defineStore('session', () => {
  const user = ref<SessionUser | null>(null)
  const lgu = ref<LguProfile>(emptyLgu())
  const loaded = ref(false)

  function apply(u: ApiUser | null) {
    user.value = u
      ? {
          id: u.id,
          name: u.name,
          username: u.username,
          isSuperAdmin: u.is_super_admin,
          role: u.role,
          roleLabel: u.role_label,
          permissions: u.permissions,
        }
      : null
    lgu.value = emptyLgu()
    if (u?.lgu)
      lgu.value = {
        ...lgu.value,
        name: u.lgu.name,
        type: u.lgu.type,
        province: u.lgu.province,
        region: u.lgu.region,
        psgc: u.lgu.psgc_code,
        office: u.lgu.office_name,
        logoUrl: u.lgu.logo_url,
      }
  }

  async function load(force = false) {
    if (loaded.value && !force) return
    try {
      apply(await fetchMe())
    } catch {
      apply(null)
    }
    loaded.value = true
  }

  async function signIn(username: string, password: string, remember: boolean) {
    apply(await login(username, password, remember))
    loaded.value = true
  }

  /** Forgets the user locally, e.g. after the server reports the session has ended. */
  function clear() {
    apply(null)
  }

  async function signOut() {
    try {
      await logout()
    } finally {
      apply(null)
    }
  }

  const isSignedIn = computed(() => user.value !== null)
  /** Whether the user may do something; the server checks again on every request. */
  const can = (permission: string) => user.value?.permissions.includes(permission) ?? false
  const lguName = computed(
    () => lgu.value.name ?? (user.value?.isSuperAdmin ? 'All LGUs · platform administration' : 'LGU not yet configured'),
  )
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

  return { user, lgu, loaded, lguName, lguInitials, isSignedIn, initials, load, signIn, signOut, clear, can }
})
