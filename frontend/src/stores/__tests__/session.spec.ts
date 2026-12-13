import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { ApiUser } from '@/lib/api'
import { useSessionStore } from '../session'

const assessor: ApiUser = {
  id: 1,
  name: 'Juan dela Cruz',
  username: 'jdc',
  email: null,
  is_super_admin: false,
  role: 'assessor',
  role_label: 'Assessor',
  permissions: ['parcels.view', 'faas.approve'],
  lgu: {
    id: 1,
    name: 'City of San Juan',
    type: 'Highly urbanized city',
    province: null,
    region: 'National Capital Region (NCR)',
    psgc_code: '1381400000',
    office_name: 'Office of the City Assessor',
    logo_url: null,
  },
}

vi.mock('@/lib/api', () => ({
  login: vi.fn<() => Promise<ApiUser>>(async () => assessor),
  logout: vi.fn<() => Promise<void>>(async () => undefined),
  fetchMe: vi.fn<() => Promise<ApiUser | null>>(async () => null),
}))

describe('session store', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('loads the user, role and LGU on sign-in', async () => {
    const session = useSessionStore()
    await session.signIn('jdc', 'secret', false)

    expect(session.isSignedIn).toBe(true)
    expect(session.user?.roleLabel).toBe('Assessor')
    expect(session.lguName).toBe('City of San Juan')
    expect(session.lguInitials).toBe('SJ')
  })

  it('answers permission checks from the role', async () => {
    const session = useSessionStore()
    await session.signIn('jdc', 'secret', false)

    expect(session.can('faas.approve')).toBe(true)
    expect(session.can('users.manage')).toBe(false)
  })

  it('forgets everything on sign-out', async () => {
    const session = useSessionStore()
    await session.signIn('jdc', 'secret', false)
    await session.signOut()

    expect(session.isSignedIn).toBe(false)
    expect(session.can('parcels.view')).toBe(false)
    expect(session.lguName).toBe('LGU not yet configured')
  })
})
