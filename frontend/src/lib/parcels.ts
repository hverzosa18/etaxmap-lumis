import axios from 'axios'
import type { FeatureCollection, MultiPolygon, Polygon } from 'geojson'
import { api } from '@/lib/api'
import type { AssessStatus, TaxStatus } from '@/data/reference'
import { boxParam, type Box } from '@/lib/viewport'

/** Parcels and owners from the API (plan Days 16–18). */

export type AssessmentCode = 'draft' | 'unassessed' | 'for_appraisal' | 'assessed'
export type TaxCode = 'paid' | 'unpaid' | 'delinquent'

export const ASSESSMENT_LABELS: Record<AssessmentCode, AssessStatus> = {
  draft: 'Draft',
  unassessed: 'Unassessed',
  for_appraisal: 'For appraisal',
  assessed: 'Assessed',
}
export const TAX_LABELS: Record<TaxCode, TaxStatus> = { paid: 'Paid', unpaid: 'Unpaid', delinquent: 'Delinquent' }
/** Statuses a person can set; "assessed" is set when a FAAS is approved. */
export const EDITABLE_ASSESSMENT: AssessmentCode[] = ['draft', 'unassessed', 'for_appraisal']

export const assessLabel = (code: AssessmentCode | null | undefined): AssessStatus => ASSESSMENT_LABELS[code ?? 'draft']
export const taxLabel = (code: TaxCode | null | undefined): TaxStatus => (code ? TAX_LABELS[code] : '—')

export interface ApiParcel {
  id: number
  pin: string | null
  barangay?: { id: number; name: string }
  barangay_id: number
  section: number | null
  lot_no: string | null
  block_no: string | null
  survey_no: string | null
  title_no: string | null
  owner?: { id: number; name: string } | null
  owner_id: number | null
  /** Null for parcels not classified yet, e.g. imported from a system that had no class. */
  classification: string | null
  area_sqm: number | null
  titled_area_sqm: number | null
  area_difference_percent: number | null
  assessment_status: AssessmentCode
  /** Only for users who may see tax status (assessors, the treasurer). */
  tax_status?: TaxCode | null
  has_geometry: boolean
  geometry?: MultiPolygon | null
  warnings: Array<{ code: string; message: string }>
  remarks: string | null
  version: number
  updated_at: string | null
}

export interface ParcelMapProps {
  id: number
  pin: string | null
  barangay_id: number
  section: number | null
  lot_no: string | null
  classification: string | null
  assessment_status: AssessmentCode
  tax_status?: TaxCode | null
  owner: string | null
  area_sqm: number | null
}
export type ParcelMap = FeatureCollection<MultiPolygon, ParcelMapProps> & { truncated: boolean }

/** Parcels in a map view; shapes simplified to what the zoom level can show. */
export async function fetchParcelMap(box: Box, zoom: number, signal?: AbortSignal): Promise<ParcelMap> {
  const { data } = await api.get<ParcelMap>('/parcels/map', { params: { bbox: boxParam(box), zoom: Math.floor(zoom) }, signal })
  return data
}

export async function fetchParcel(id: number): Promise<ApiParcel> {
  const { data } = await api.get<{ data: ApiParcel }>(`/parcels/${id}`)
  return data.data
}

export interface ParcelFilters {
  q?: string
  barangay_id?: number | ''
  /** A class code, or 'none' for parcels not classified yet. */
  classification?: string
  assessment_status?: AssessmentCode | ''
}

export interface ParcelPage {
  data: ApiParcel[]
  next_cursor: string | null
}

export async function listParcels(filters: ParcelFilters, cursor?: string | null, perPage = 50): Promise<ParcelPage> {
  const params: Record<string, string | number> = { per_page: perPage }
  for (const [k, v] of Object.entries(filters)) if (v !== '' && v != null) params[`filter[${k}]`] = String(v).trim()
  if (cursor) params.cursor = cursor
  const { data } = await api.get<{ data: ApiParcel[]; meta: { next_cursor: string | null } }>('/parcels', { params })
  return { data: data.data, next_cursor: data.meta.next_cursor }
}

/** True when the search text looks like a PIN (at least nine digits, with dashes or spaces). */
export const looksLikePin = (q: string) => /^[\d\s-]+$/.test(q) && q.replace(/\D/g, '').length >= 9

/** Search by PIN, owner, lot no. or title no.: an exact PIN goes straight to that parcel. */
export async function findParcels(query: string): Promise<ApiParcel[]> {
  const q = query.trim()
  if (!q) return []
  if (looksLikePin(q)) {
    try {
      const { data } = await api.get<{ data: ApiParcel }>(`/parcels/by-pin/${encodeURIComponent(q)}`)
      return [data.data]
    } catch (e) {
      if (!(axios.isAxiosError(e) && e.response?.status === 404)) throw e
    }
  }
  return (await listParcels({ q }, null, 10)).data
}

export type ParcelChanges = Partial<
  Pick<ApiParcel, 'pin' | 'barangay_id' | 'lot_no' | 'block_no' | 'survey_no' | 'title_no' | 'owner_id' | 'classification' | 'titled_area_sqm' | 'assessment_status' | 'remarks'>
>

/** A shape change, and whether to save it even though it overlaps other parcels. */
export interface ShapeChange {
  geometry?: Polygon | MultiPolygon
  accept_overlaps?: boolean
}

export async function updateParcel(id: number, version: number, changes: ParcelChanges & ShapeChange): Promise<ApiParcel> {
  const { data } = await api.patch<{ data: ApiParcel }>(`/parcels/${id}`, { ...changes, version })
  return data.data
}

// --- Drawing tools (plan Week 6) ---

/** Where a shape overlaps other parcels: one feature per parcel, largest overlap first. */
export type Overlaps = FeatureCollection<Polygon | MultiPolygon, { parcel_id: number; pin: string | null; overlap_sqm: number }>

/** A drawn parcel: barangay and class may be left out (taken from the map / set later). */
export interface NewParcel extends ShapeChange {
  geometry: Polygon | MultiPolygon
  barangay_id?: number | null
  lot_no?: string | null
  classification?: string | null
}

export async function createParcel(parcel: NewParcel): Promise<ApiParcel> {
  const { data } = await api.post<{ data: ApiParcel }>('/parcels', parcel)
  return data.data
}

export async function deleteParcel(id: number): Promise<void> {
  await api.delete(`/parcels/${id}`)
}

export interface ShapeCheck {
  tolerance_sqm: number
  /** The barangay whose outline holds the shape, if any. */
  barangay_id: number | null
  overlaps: Overlaps
}

/** Overlaps and barangay for a shape before it is saved; ignoreId leaves out the parcel being edited. */
export async function checkShape(geometry: Polygon | MultiPolygon, ignoreId?: number | null, signal?: AbortSignal): Promise<ShapeCheck> {
  const { data } = await api.post<{ data: ShapeCheck }>('/parcels/shape-check', { geometry, ignore_parcel_id: ignoreId ?? null }, { signal })
  return data.data
}

/** The overlaps a refused save sent back (HTTP 422 with an overlaps collection), if any. */
export function overlapsFrom(e: unknown): Overlaps | null {
  if (!axios.isAxiosError(e) || e.response?.status !== 422) return null
  const overlaps = (e.response.data as { overlaps?: Overlaps } | undefined)?.overlaps
  return overlaps?.features?.length ? overlaps : null
}

export interface ShapeVersion {
  id: number
  version: number
  area_sqm: number | null
  replaced_by: string | null
  replaced_at: string
  geometry: MultiPolygon
}

/** The parcel's earlier shapes, newest first. */
export async function fetchShapeVersions(id: number): Promise<ShapeVersion[]> {
  const { data } = await api.get<{ data: ShapeVersion[] }>(`/parcels/${id}/shapes`)
  return data.data
}

// --- Owners ---

export type OwnerKind = 'individual' | 'company' | 'government' | 'other'

export interface ApiOwner {
  id: number
  kind: OwnerKind
  name: string
  tin: string | null
  address: string | null
  contact_number: string | null
  similarity?: number
}

export async function searchOwners(q: string): Promise<ApiOwner[]> {
  const { data } = await api.get<{ data: ApiOwner[] }>('/owners', { params: { q, per_page: 8 } })
  return data.data
}

export async function createOwner(owner: { kind: OwnerKind; name: string; tin?: string | null; address?: string | null }) {
  const { data } = await api.post<{ data: ApiOwner; meta: { possible_duplicates: ApiOwner[] } }>('/owners', owner)
  return data
}

// --- Change history (plan Day 26) ---

export interface HistoryChange {
  field: string
  label: string
  old: string | null
  new: string | null
}

export interface HistoryEntry {
  id: number
  event: 'created' | 'updated' | 'deleted' | 'restored'
  at: string
  user: { id: number; name: string } | null
  changes: HistoryChange[]
}

export async function fetchParcelHistory(id: number, cursor?: string | null) {
  const { data } = await api.get<{ data: HistoryEntry[]; meta: { next_cursor: string | null } }>(`/parcels/${id}/history`, {
    params: cursor ? { cursor } : {},
  })
  return { data: data.data, next_cursor: data.meta.next_cursor }
}
