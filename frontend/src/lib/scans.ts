/** Cadastral scans and outside map layers (plan Day 48). */
import { api } from './api'

export type ScanStatus = 'uploaded' | 'processing' | 'ready' | 'failed'

export interface MapScan {
  id: number
  name: string
  original_name: string
  status: ScanStatus
  error: string | null
  /** [minLng, minLat, maxLng, maxLat] */
  bounds: [number, number, number, number] | null
  min_zoom: number | null
  max_zoom: number | null
  tile_count: number
  uploaded_by: string | null
  created_at: string | null
  tile_url: string | null
}

export const scanWorking = (s: MapScan) => s.status === 'uploaded' || s.status === 'processing'

export async function listScans(): Promise<MapScan[]> {
  return (await api.get<{ data: MapScan[] }>('/scans')).data.data
}

export async function uploadScan(file: File, name: string, sourceSrs: string | null, onProgress?: (percent: number) => void): Promise<MapScan> {
  const body = new FormData()
  body.append('file', file)
  if (name.trim()) body.append('name', name.trim())
  if (sourceSrs) body.append('source_srs', sourceSrs)
  const { data } = await api.post<{ data: MapScan }>('/scans', body, {
    onUploadProgress: (e) => e.total && onProgress?.(Math.round((e.loaded / e.total) * 100)),
  })
  return data.data
}

export async function renameScan(id: number, name: string): Promise<MapScan> {
  return (await api.patch<{ data: MapScan }>(`/scans/${id}`, { name })).data.data
}

export async function deleteScan(id: number): Promise<void> {
  await api.delete(`/scans/${id}`)
}

export interface TileSource {
  url: string
  attribution: string
  max_zoom: number
}

/** Satellite imagery and a roads overlay, when this server is set up with them. */
export async function fetchMapSources(): Promise<{ satellite: TileSource | null; roads: TileSource | null }> {
  return (await api.get('/map/sources')).data.data
}
