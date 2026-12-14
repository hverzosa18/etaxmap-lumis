/** Data imports (plan Week 8): upload, map columns, check every row, then import. */
import type { FeatureCollection, Geometry } from 'geojson'
import { api } from './api'

export type ImportStatus = 'uploaded' | 'reading' | 'mapping' | 'validating' | 'validated' | 'committing' | 'committed' | 'failed'
export type ImportKind = 'parcels' | 'attributes'
export type RowLevel = 'ok' | 'warning' | 'error' | 'skipped'

/** Statuses in which a background job is working on the import. */
export const RUNNING: ImportStatus[] = ['uploaded', 'reading', 'validating', 'committing']

export interface ImportCounts {
  rows?: number
  ok?: number
  warning?: number
  error?: number
  skipped?: number
  excluded?: number
  create?: number
  update?: number
  created?: number
  updated?: number
  owners_created?: number
}

export interface ImportSummary {
  id: number
  kind: ImportKind
  format: string
  original_name: string
  status: ImportStatus
  error: string | null
  progress: number
  progress_total: number
  row_count: number
  counts: ImportCounts
  started_by: string | null
  created_at: string | null
  validated_at: string | null
  committed_at: string | null
}

export interface ImportDetail extends ImportSummary {
  source_srs: string | null
  detected_srs: string | null
  /** GDAL layers, CAD layers or sheets, with how many rows and closed shapes each has. */
  layers: Array<{ name: string; rows: number; shapes: number }>
  columns: Array<{ name: string; samples: string[] }>
  /** Parcel field => column of the file. */
  mapping: Record<string, string>
  options: { layers?: string[] | null; existing?: 'skip' | 'update'; match_by?: 'pin' | 'lot_no' }
  fields: Array<{ key: string; label: string }>
}

export interface ImportRow {
  id: number
  row_no: number
  layer: string | null
  attributes: Record<string, string | null>
  values: Record<string, unknown> & { changes?: Record<string, [unknown, unknown]> }
  messages: Array<{ level: 'error' | 'warning' | 'info'; text: string }>
  level: RowLevel
  action: 'create' | 'update' | 'skip'
  parcel_id: number | null
  parcel_pin: string | null
  area_sqm: number | null
}

export interface SourceSrs {
  code: string
  label: string
}

export async function listImports(): Promise<{ data: ImportSummary[]; meta: { source_srs: SourceSrs[] } }> {
  const { data } = await api.get('/imports')
  return data
}

export async function uploadImport(file: File, sourceSrs: string | null, onProgress?: (percent: number) => void): Promise<ImportSummary> {
  const body = new FormData()
  body.append('file', file)
  if (sourceSrs) body.append('source_srs', sourceSrs)
  const { data } = await api.post<{ data: ImportSummary }>('/imports', body, {
    onUploadProgress: (e) => e.total && onProgress?.(Math.round((e.loaded / e.total) * 100)),
  })
  return data.data
}

export async function fetchImport(id: number): Promise<ImportDetail> {
  const { data } = await api.get<{ data: ImportDetail }>(`/imports/${id}`)
  return data.data
}

export interface MappingChoice {
  mapping: Record<string, string | null>
  layers?: string[] | null
  existing?: 'skip' | 'update'
  match_by?: 'pin' | 'lot_no'
}

/** Saves the mapping and checks every row in the background. */
export async function checkImport(id: number, choice: MappingChoice): Promise<ImportDetail> {
  const { data } = await api.put<{ data: ImportDetail }>(`/imports/${id}/mapping`, choice)
  return data.data
}

export async function fetchImportRows(id: number, level: RowLevel | 'problems' | '', cursor?: string | null) {
  const { data } = await api.get<{ data: ImportRow[]; meta: { next_cursor: string | null } }>(`/imports/${id}/rows`, {
    params: { level: level || undefined, cursor: cursor || undefined, per_page: 50 },
  })
  return data
}

export type ImportMap = FeatureCollection<Geometry, { id: number; row_no: number; level: RowLevel | null; action: string | null }> & { truncated: boolean }

export async function fetchImportMap(id: number): Promise<ImportMap> {
  const { data } = await api.get<ImportMap>(`/imports/${id}/map`)
  return data
}

export async function commitImport(id: number): Promise<ImportDetail> {
  const { data } = await api.post<{ data: ImportDetail }>(`/imports/${id}/commit`)
  return data.data
}

export async function deleteImport(id: number): Promise<void> {
  await api.delete(`/imports/${id}`)
}

/** The validation report (CSV) for the browser to download. */
export const reportUrl = (id: number) => `/api/imports/${id}/report`

export const FORMAT_LABELS: Record<string, string> = {
  shapefile: 'Shapefile', geojson: 'GeoJSON', kml: 'KML', gpkg: 'GeoPackage', dxf: 'DXF (CAD)', dwg: 'DWG (CAD)',
  csv: 'CSV', xlsx: 'Excel', ods: 'OpenDocument',
}

export const STATUS_LABELS: Record<ImportStatus, string> = {
  uploaded: 'Waiting to be read', reading: 'Reading the file', mapping: 'Choose columns', validating: 'Checking rows',
  validated: 'Checked, ready to import', committing: 'Importing', committed: 'Imported', failed: 'Could not be read',
}

/** Extensions the upload accepts (the server checks again). */
export const ACCEPT = '.zip,.geojson,.json,.kml,.kmz,.gpkg,.dxf,.dwg,.csv,.xlsx,.ods'
/** Files that never say their coordinate system (CAD), or may not (a Shapefile without .prj). */
export const mayNeedSrs = (name: string) => /\.(dxf|dwg|zip)$/i.test(name)
export const isTable = (name: string) => /\.(csv|xlsx|ods)$/i.test(name)
