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
