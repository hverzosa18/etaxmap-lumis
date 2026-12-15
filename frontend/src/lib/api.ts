import axios from 'axios'
import type { Feature, FeatureCollection, MultiPolygon, Polygon } from 'geojson'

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

/** Plain-language messages for responses that carry no validation errors (plan Day 27). */
const STATUS_MESSAGES: Record<number, string> = {
  401: 'You have been signed out. Sign in again to continue.',
  403: 'Your role does not allow this. Ask your System Admin if you need it.',
  404: 'This record no longer exists. It may have been deleted.',
  409: 'Someone else changed this while you were working. Reload it and try again.',
  419: 'Your session expired. Reload the page and sign in again.',
  429: 'Too many attempts. Wait a minute and try again.',
}

/** The first validation message from a Laravel response, or a plain one for its status. */
export function errorMessage(e: unknown, fallback = 'Something went wrong. Try again.'): string {
  if (axios.isAxiosError(e)) {
    const errors = e.response?.data?.errors as Record<string, string[]> | undefined
    const first = errors && Object.values(errors)[0]?.[0]
    if (first) return first
    if (e.code === 'ECONNABORTED' || !e.response) return 'The server could not be reached. Check your connection.'
    const status = e.response.status
    if (STATUS_MESSAGES[status]) return STATUS_MESSAGES[status]
    if (status >= 500) return 'The server had a problem. Try again; if it keeps happening, tell your System Admin.'
  }
  return fallback
}

/**
 * Laravel's 422 errors as the first message per form field, for showing under each field.
 * `rename` maps API names onto form names, e.g. { owner_id: 'owner' }; nested names such as
 * "config.tax_rates.basic_percent" keep their dots.
 */
export function fieldErrors(e: unknown, rename: Record<string, string> = {}): Record<string, string> {
  if (!axios.isAxiosError(e) || e.response?.status !== 422) return {}
  const errors = (e.response.data?.errors ?? {}) as Record<string, string[]>
  return Object.fromEntries(Object.entries(errors).map(([k, v]) => [rename[k] ?? k, v[0] ?? '']))
}

// --- Reference data for the signed-in LGU ---

export interface ApiBarangay {
  id: number
  name: string
  psgc_code: string | null
  correspondence_code: string | null
  has_boundary: boolean
  boundary_source: BoundarySource
  parcels: number
  parcels_without_pin: number
  parcels_without_geometry: number
  buildings: number
  businesses: number
  /** The barangay's own PIN segments, e.g. { district: '01', barangay: '003' } (plan Day 38). */
  pin_codes: Partial<Record<PinSegmentKey, string>>
}

export async function fetchBarangays(): Promise<ApiBarangay[]> {
  const { data } = await api.get<{ data: ApiBarangay[] }>('/barangays')
  return data.data
}

export async function updateBarangayPinCodes(id: number, pinCodes: Partial<Record<PinSegmentKey, string>>): Promise<ApiBarangay> {
  const { data } = await api.patch<{ data: ApiBarangay }>(`/barangays/${id}`, { pin_codes: pinCodes })
  return data.data
}

// --- LGU profile and configuration (plan Days 11-12) ---

export type PinSegmentKey = 'province' | 'municipality' | 'district' | 'barangay' | 'section' | 'parcel'

export interface LguConfig {
  pin_format: {
    separator: '-' | ''
    segments: Array<{ key: PinSegmentKey; length: number }>
    /** Fixed segments every barangay shares, e.g. { province: '116' } (plan Day 38). */
    codes?: Partial<Record<PinSegmentKey, string>>
  }
  classifications: Array<{ code: string; name: string; color: string }>
  tax_rates: { basic_percent: number | null; sef_percent: number | null }
  machinery: { depreciation_percent_per_year: number | null; minimum_residual_percent: number | null }
  active_smv: { ordinance_no: string; effective_year: number } | null
  /** Warn when a parcel's mapped and titled areas differ by more than this percentage. */
  mapping: { area_tolerance_percent: number; overlap_tolerance_sqm?: number }
  /** Tax map colours by status (plan Day 47). */
  map_colors: {
    assessment: Record<'draft' | 'unassessed' | 'for_appraisal' | 'assessed', string>
    tax: Record<'paid' | 'unpaid' | 'delinquent' | 'none', string>
  }
}

export interface ApiLguDetail {
  id: number
  name: string
  type: string
  province: string | null
  region: string
  psgc_code: string
  correspondence_code: string | null
  income_class: string | null
  office_name: string | null
  logo_url: string | null
  config: LguConfig
}

export async function fetchLgu(): Promise<ApiLguDetail> {
  return (await api.get<{ data: ApiLguDetail }>('/lgu')).data.data
}

export async function updateLguProfile(profile: { office_name: string | null; income_class: string | null }) {
  return (await api.patch<{ data: ApiLguDetail }>('/lgu', profile)).data.data
}

export async function updateLguConfig(config: LguConfig) {
  return (await api.put<{ data: ApiLguDetail }>('/lgu/config', { config })).data.data
}

export async function uploadLguLogo(file: File) {
  const form = new FormData()
  form.append('logo', file)
  return (await api.post<{ data: ApiLguDetail }>('/lgu/logo', form)).data.data
}

export async function deleteLguLogo() {
  return (await api.delete<{ data: ApiLguDetail }>('/lgu/logo')).data.data
}

/** Every validation message from a Laravel 422 response. */
export function errorMessages(e: unknown): string[] {
  if (axios.isAxiosError(e)) {
    const errors = e.response?.data?.errors as Record<string, string[]> | undefined
    if (errors) return Object.values(errors).flat()
    const message = e.response?.data?.message as string | undefined
    if (message) return [message]
  }
  return [errorMessage(e)]
}

// --- Barangay boundary uploads (plan Day 14) ---

export type BoundaryImportStatus = 'uploaded' | 'processing' | 'ready' | 'failed' | 'saved'

export interface BoundaryImportSummary {
  id: number
  original_name: string
  status: BoundaryImportStatus
  error: string | null
  source_srs: string | null
  feature_count: number
  skipped_count: number
  matched_count: number
  uploaded_by: string | null
  created_at: string
  saved_at: string | null
}

export interface BoundaryFeature {
  id: number
  label: string | null
  properties: Record<string, unknown>
  barangay_id: number | null
  match_method: 'code' | 'name' | 'manual' | null
  area_hectares: number
  geometry: Polygon | MultiPolygon
}

export interface BoundaryImport extends BoundaryImportSummary {
  features: BoundaryFeature[]
}

/** Coordinate systems offered when a Shapefile has no .prj (same list as the API). */
export const SOURCE_SRS: Array<{ code: string; name: string }> = [
  { code: 'EPSG:4326', name: 'WGS 84 (longitude/latitude)' },
  { code: 'EPSG:3123', name: 'PRS92 / Philippines zone 3 (most of Luzon, NCR)' },
  { code: 'EPSG:3124', name: 'PRS92 / Philippines zone 4' },
  { code: 'EPSG:3125', name: 'PRS92 / Philippines zone 5' },
  { code: 'EPSG:25393', name: 'Luzon 1911 / Philippines zone III' },
  { code: 'EPSG:25394', name: 'Luzon 1911 / Philippines zone IV' },
  { code: 'EPSG:32651', name: 'WGS 84 / UTM zone 51N' },
  { code: 'EPSG:32650', name: 'WGS 84 / UTM zone 50N' },
]

export async function fetchBoundaryImports() {
  return (await api.get<{ data: BoundaryImportSummary[] }>('/boundary-imports')).data.data
}

export async function fetchBoundaryImport(id: number) {
  return (await api.get<{ data: BoundaryImport }>(`/boundary-imports/${id}`)).data.data
}

export async function uploadBoundaryFile(file: File, sourceSrs: string | null) {
  const form = new FormData()
  form.append('file', file)
  if (sourceSrs) form.append('source_srs', sourceSrs)
  return (await api.post<{ data: BoundaryImportSummary }>('/boundary-imports', form)).data.data
}

export async function updateBoundaryMatches(id: number, matches: Array<{ feature_id: number; barangay_id: number | null }>) {
  return (await api.put<{ data: BoundaryImport }>(`/boundary-imports/${id}/matches`, { matches })).data.data
}

export async function saveBoundaryImport(id: number) {
  return (await api.post<{ data: BoundaryImportSummary & { saved_count: number } }>(`/boundary-imports/${id}/save`)).data.data
}

/** Barangay boundaries as GeoJSON, for the Tax Map's barangay layer (plan Day 15). */
export async function fetchBarangayBoundaries() {
  return (await api.get<FeatureCollection<MultiPolygon, { id: number; name: string; psgc_code: string | null; provisional: boolean }>>('/barangays/boundaries'))
    .data
}

/** The LGU's outline: its barangay boundaries merged. Geometry is null until one has a boundary. */
/** 'uploaded' (official file), 'traced' (provisional, from parcels) or 'drawn' (edited on the map); null without a boundary. */
export type BoundarySource = 'uploaded' | 'traced' | 'drawn' | null

/** An earlier outline of a barangay, kept when it was edited on the map or replaced by an upload. */
export interface BoundaryVersion {
  id: number
  boundary_source: BoundarySource
  replaced_how: 'drawn' | 'uploaded' | 'restored'
  replaced_by: string | null
  reason: string | null
  replaced_at: string | null
  area_ha: number
  geometry: MultiPolygon
}

export interface BarangayOutline {
  id: number
  name: string
  boundary_source: BoundarySource
  geometry: MultiPolygon | null
  area_ha: number | null
  versions: BoundaryVersion[]
}

/** What a changed outline would do, returned instead of saving until the user confirms. */
export interface OutlineCheck {
  overlaps: { barangay: string; overlap_sqm: number; geometry: Polygon | MultiPolygon }[]
  parcels_outside: number
  sample_pins: string[]
  area_ha: number
  change_ha: number
}

export async function fetchBarangayOutline(id: number) {
  return (await api.get<{ data: BarangayOutline }>(`/barangays/${id}/boundary`)).data.data
}

export async function saveBarangayOutline(
  id: number,
  body: { geometry: Polygon | MultiPolygon; reason?: string | null; accept_warnings?: boolean; restored?: boolean },
) {
  return (await api.put<{ data: BarangayOutline }>(`/barangays/${id}/boundary`, body)).data.data
}

export async function fetchLguOutline() {
  return (await api.get<Feature<MultiPolygon | null, { name: string | null; barangays: number; provisional: boolean }>>('/barangays/outline')).data
}

// --- User management (plan Day 15) ---

export interface ManagedUser {
  id: number
  name: string
  username: string
  email: string
  role: string | null
  role_label: string | null
  is_active: boolean
  last_login_at: string | null
}

export async function fetchUsers() {
  return (await api.get<{ data: ManagedUser[]; roles: Array<{ value: string; label: string }> }>('/users')).data
}

export async function createUser(user: { name: string; username: string; email: string; role: string; password: string }) {
  return (await api.post<{ data: ManagedUser }>('/users', user)).data.data
}

export async function updateUser(id: number, changes: Partial<Pick<ManagedUser, 'name' | 'email' | 'role' | 'is_active'>>) {
  return (await api.patch<{ data: ManagedUser }>(`/users/${id}`, changes)).data.data
}

export async function resetUserPassword(id: number, password: string) {
  return (await api.put<{ data: ManagedUser }>(`/users/${id}/password`, { password })).data.data
}
