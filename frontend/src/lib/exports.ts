/** Parcel exports (plan Day 46): the filtered parcel list as a file, written in the background. */
import { api } from './api'

export type ExportFormat = 'geojson' | 'shapefile' | 'kml' | 'csv' | 'xlsx'
export type ExportStatus = 'queued' | 'running' | 'ready' | 'failed'

export interface ParcelExport {
  id: number
  format: ExportFormat
  format_label: string
  filters: Record<string, string>
  status: ExportStatus
  error: string | null
  row_count: number
  file_name: string | null
  size: number
  created_at: string | null
  expires_at: string | null
}

export const isWorking = (e: ParcelExport) => e.status === 'queued' || e.status === 'running'

export async function listExports(): Promise<{ data: ParcelExport[]; meta: { formats: Array<{ key: ExportFormat; label: string }> } }> {
  const { data } = await api.get('/exports')
  return data
}

export async function startExport(format: ExportFormat, filters: Record<string, string | number>): Promise<ParcelExport> {
  const { data } = await api.post<{ data: ParcelExport }>('/exports', { format, filters })
  return data.data
}

export async function deleteExport(id: number): Promise<void> {
  await api.delete(`/exports/${id}`)
}

/** Downloaded through the app with the signed-in session. */
export const downloadUrl = (id: number) => `/api/exports/${id}/download`
