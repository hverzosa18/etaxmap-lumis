import axios from 'axios'

/**
 * API client for the Laravel backend. Requests go to /api on the same origin
 * (Vite proxies them in development, Nginx in production).
 * withCredentials + XSRF cookie support Sanctum SPA authentication.
 */
export const api = axios.create({
  baseURL: '/api',
  withCredentials: true,
  withXSRFToken: true,
  headers: { Accept: 'application/json' },
})

export interface HealthCheck {
  ok: boolean
  detail: string
}

export interface HealthResponse {
  status: 'ok' | 'degraded'
  app: string
  environment: string
  checks: Record<'database' | 'redis' | 'storage', HealthCheck>
}

export async function fetchHealth(): Promise<HealthResponse> {
  // A 503 still carries the check details, so accept it as a response.
  const { data } = await api.get<HealthResponse>('/health', { validateStatus: (s) => s === 200 || s === 503 })
  return data
}

// --- Authentication (Sanctum SPA cookie session) ---

export interface ApiLgu {
  id: number
  name: string
  type: string
  province: string | null
  region: string
  psgc_code: string
  office_name: string | null
  logo_url: string | null
}

export interface ApiUser {
  id: number
  name: string
  username: string
  email: string | null
  is_super_admin: boolean
  role: string | null
  role_label: string | null
  permissions: string[]
  lgu: ApiLgu | null
}

/** Sets the XSRF-TOKEN cookie that axios sends back on state-changing requests. */
async function csrfCookie() {
  await axios.get('/sanctum/csrf-cookie', { withCredentials: true })
}

export async function login(username: string, password: string, remember: boolean): Promise<ApiUser> {
  await csrfCookie()
  const { data } = await api.post<{ data: ApiUser }>('/auth/login', { username, password, remember })
  return data.data
}

/** The signed-in user, or null when there is no session. */
export async function fetchMe(): Promise<ApiUser | null> {
  try {
    const { data } = await api.get<{ data: ApiUser }>('/auth/me')
    return data.data
  } catch (e) {
    if (axios.isAxiosError(e) && e.response?.status === 401) return null
    throw e
  }
}

export async function logout(): Promise<void> {
  await csrfCookie()
  await api.post('/auth/logout')
}

/** The first validation message from a Laravel 422/429 response, or a generic one. */
export function errorMessage(e: unknown, fallback = 'Something went wrong. Try again.'): string {
  if (axios.isAxiosError(e)) {
    const errors = e.response?.data?.errors as Record<string, string[]> | undefined
    const first = errors && Object.values(errors)[0]?.[0]
    if (first) return first
    if (!e.response) return 'The server could not be reached. Check your connection.'
  }
  return fallback
}

// --- Reference data for the signed-in LGU ---

export interface ApiBarangay {
  id: number
  name: string
  psgc_code: string | null
  correspondence_code: string | null
  has_boundary: boolean
  parcels: number
  parcels_without_pin: number
  parcels_without_geometry: number
  buildings: number
}

export async function fetchBarangays(): Promise<ApiBarangay[]> {
  const { data } = await api.get<{ data: ApiBarangay[] }>('/barangays')
  return data.data
}
