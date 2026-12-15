import axios from 'axios'
import type { FeatureCollection, LineString, MultiLineString, MultiPolygon, Polygon } from 'geojson'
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
  /** Retired, by a split or merge or on its own: kept with its PIN, read-only (plan Days 36-37). */
  retired_at?: string | null
  /** Why it was retired on its own, and by whom (null after a split or merge). */
  retired_reason?: string | null
  retired_by?: string | null
  /** Where it came from, and what replaced it. */
  parents?: LinkedParcel[]
  children?: LinkedParcel[]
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
  /** Parcels created by one data import (Import Data links here). */
  import?: number | ''
  /** Parcels of one declared owner (global search links here). */
  owner_id?: number | ''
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

/** Takes a parcel off the map on its own (Assessors): it keeps its record and its PIN. */
export async function retireParcel(id: number, version: number, reason: string): Promise<ApiParcel> {
  return (await api.post<{ data: ApiParcel }>(`/parcels/${id}/retire`, { version, reason })).data.data
}

/** Undoes a retirement; refused with the overlaps when parcels were drawn over it meanwhile, unless accepted. */
export async function restoreParcel(id: number, version: number, acceptOverlaps = false): Promise<ApiParcel> {
  return (await api.post<{ data: ApiParcel }>(`/parcels/${id}/restore`, { version, accept_overlaps: acceptOverlaps })).data.data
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

/** A parcel this one came from or was replaced by. */
export interface LinkedParcel {
  id: number
  pin: string | null
  kind: 'split' | 'merge' | null
}

// --- Split and merge (plan Days 36-37) ---

export interface SplitPreview {
  pieces: Array<{ geometry: Polygon; area_sqm: number }>
  valid: boolean
}

/** The pieces the line(s) would cut the parcel into; nothing is saved. */
export async function previewSplit(id: number, version: number, line: LineString | MultiLineString): Promise<SplitPreview> {
  const { data } = await api.post<{ data: SplitPreview }>(`/parcels/${id}/split`, { line, version, preview: true })
  return data.data
}

/** Splits the parcel: new draft parcels without PINs; the old one is retired. */
export async function splitParcel(id: number, version: number, line: LineString | MultiLineString): Promise<ApiParcel[]> {
  const { data } = await api.post<{ data: ApiParcel[] }>(`/parcels/${id}/split`, { line, version })
  return data.data
}

export interface MergePreview {
  geometry: MultiPolygon
  area_sqm: number
  /** Small gaps between the parcels were closed. */
  gap_closed: boolean
}

export async function previewMerge(parcels: Array<{ id: number; version: number }>): Promise<MergePreview> {
  const { data } = await api.post<{ data: MergePreview }>('/parcels/merge', { parcels, preview: true })
  return data.data
}

export async function mergeParcels(parcels: Array<{ id: number; version: number }>): Promise<ApiParcel> {
  const { data } = await api.post<{ data: ApiParcel }>('/parcels/merge', { parcels })
  return data.data
}

// --- PIN assignment (plan Days 38 and 40) ---

export interface PendingPin {
  id: number
  barangay: { id: number; name: string }
  section: number | null
  lot_no: string | null
  owner: { id: number; name: string } | null
  area_sqm: number | null
  has_geometry: boolean
  assessment_status: AssessmentCode
  /** The PIN it would get now; null with the reasons in missing. */
  suggested_pin: string | null
  missing: string[]
  /** A PIN typed by hand, waiting for an Assessor. */
  request: { id: number; pin: string } | null
  version: number
}

export async function fetchPendingPins(params: { barangay_id?: number | null; section?: number | null; cursor?: string | null }) {
  const { data } = await api.get<{ data: PendingPin[]; meta: { next_cursor: string | null; total: number } }>('/pins/pending', {
    params: { barangay_id: params.barangay_id || undefined, section: params.section ?? undefined, cursor: params.cursor || undefined, per_page: 100 },
  })
  return data
}

/** Gives the parcel the next PIN in its barangay and section. */
export async function assignPin(id: number): Promise<string> {
  const { data } = await api.post<{ data: { pin: string } }>(`/parcels/${id}/pin`)
  return data.data.pin
}

export interface AssignResult {
  id: number
  pin: string | null
  error: string | null
}

export async function assignPins(ids: number[]) {
  const { data } = await api.post<{ data: AssignResult[]; meta: { assigned: number; failed: number } }>('/pins/assign', { parcel_ids: ids })
  return data
}

export type PinRequestStatus = 'pending' | 'approved' | 'rejected'

export interface PinRequest {
  id: number
  parcel: { id: number; pin: string | null; section: number | null; lot_no: string | null; barangay: string | null; retired: boolean } | null
  pin: string
  suggested_pin: string | null
  reason: string
  status: PinRequestStatus
  requested_by: string | null
  requested_at: string | null
  decided_by: string | null
  decided_at: string | null
  decision_note: string | null
}

/** A PIN typed by hand: set at once for an Assessor, otherwise sent to one for approval. */
export async function requestPin(id: number, pin: string, reason: string): Promise<PinRequest> {
  const { data } = await api.post<{ data: PinRequest }>(`/parcels/${id}/pin-requests`, { pin, reason })
  return data.data
}

export async function fetchPinRequests(status: PinRequestStatus | 'all' = 'pending'): Promise<PinRequest[]> {
  const { data } = await api.get<{ data: PinRequest[] }>('/pin-requests', { params: { status } })
  return data.data
}

export async function approvePinRequest(id: number, note?: string): Promise<PinRequest> {
  const { data } = await api.post<{ data: PinRequest }>(`/pin-requests/${id}/approve`, { note: note || null })
  return data.data
}

export async function rejectPinRequest(id: number, note: string): Promise<PinRequest> {
  const { data } = await api.post<{ data: PinRequest }>(`/pin-requests/${id}/reject`, { note })
  return data.data
}

export interface RetiredPin {
  id: number
  pin: string | null
  barangay: { id: number; name: string }
  section: number | null
  area_sqm: number | null
  retired_at: string | null
  /** 'retired': retired on its own, with a reason. */
  kind: 'split' | 'merge' | 'retired' | null
  reason: string | null
  children: Array<{ id: number; pin: string | null }>
}

export async function fetchRetiredPins(params: { barangay_id?: number | null; q?: string; cursor?: string | null }) {
  const { data } = await api.get<{ data: RetiredPin[]; meta: { next_cursor: string | null } }>('/pins/retired', {
    params: { barangay_id: params.barangay_id || undefined, q: params.q || undefined, cursor: params.cursor || undefined },
  })
  return data
}

// --- Tax map sections (plan Day 39) ---

export interface ApiSection {
  id: number
  barangay_id: number
  barangay: string | null
  number: number
  name: string | null
  has_boundary: boolean
  /** 'drawn' by hand or 'traced' (provisional, from parcels). */
  boundary_source: 'drawn' | 'traced' | null
  parcels: number
  without_pin: number
  geometry?: MultiPolygon | null
}

export async function fetchSections(barangayId?: number | null): Promise<ApiSection[]> {
  const { data } = await api.get<{ data: ApiSection[] }>('/sections', { params: { barangay_id: barangayId || undefined } })
  return data.data
}

export async function fetchSection(id: number): Promise<ApiSection> {
  const { data } = await api.get<{ data: ApiSection }>(`/sections/${id}`)
  return data.data
}

export type SectionMap = FeatureCollection<MultiPolygon, { id: number; barangay_id: number; number: number; name: string | null; provisional: boolean }>

export async function fetchSectionMap(): Promise<SectionMap> {
  const { data } = await api.get<SectionMap>('/sections/map')
  return data
}

export interface SectionChanges {
  name?: string | null
  geometry?: Polygon | MultiPolygon | null
}

export async function createSection(section: SectionChanges & { barangay_id: number; number: number }): Promise<ApiSection> {
  const { data } = await api.post<{ data: ApiSection }>('/sections', section)
  return data.data
}

export async function updateSection(id: number, changes: SectionChanges): Promise<ApiSection> {
  const { data } = await api.patch<{ data: ApiSection }>(`/sections/${id}`, changes)
  return data.data
}

export async function deleteSection(id: number): Promise<void> {
  await api.delete(`/sections/${id}`)
}

/** Creates sections from the parcels' section numbers and traces outlines for those without one. */
export async function traceSections(): Promise<{ created: number; traced: number; kept: number; without_outline: string[] }> {
  const { data } = await api.post<{ data: { created: number; traced: number; kept: number; without_outline: string[] } }>('/sections/trace')
  return data.data
}
