/** Photos of buildings and parcels (plan Days 59-60). */
import { api } from '@/lib/api'

export type PhotoOwner = 'building' | 'parcel'

export interface ApiPhoto {
  id: number
  of: PhotoOwner
  of_id: number
  status: 'processing' | 'ready' | 'failed'
  caption: string | null
  original_name: string
  width: number | null
  height: number | null
  size: number
  taken_at: string | null
  location: { lat: number; lng: number } | null
  url: string
  thumb_url: string
  uploaded_by: string | null
  created_at: string | null
}

export interface PhotoMarker {
  id: number
  of: PhotoOwner
  of_id: number
  parcel_id: number | null
  caption: string | null
  taken_at: string | null
  lat: number
  lng: number
  thumb_url: string
}

const base = (of: PhotoOwner, id: number) => `/${of === 'building' ? 'buildings' : 'parcels'}/${id}/photos`

export async function listPhotos(of: PhotoOwner, id: number): Promise<ApiPhoto[]> {
  return (await api.get<{ data: ApiPhoto[] }>(base(of, id))).data.data
}

export async function uploadPhoto(of: PhotoOwner, id: number, file: File, caption?: string): Promise<ApiPhoto> {
  const form = new FormData()
  form.append('photo', file)
  if (caption) form.append('caption', caption)
  return (await api.post<{ data: ApiPhoto }>(base(of, id), form)).data.data
}

export async function captionPhoto(id: number, caption: string | null): Promise<ApiPhoto> {
  return (await api.patch<{ data: ApiPhoto }>(`/photos/${id}`, { caption })).data.data
}

export async function deletePhoto(id: number): Promise<void> {
  await api.delete(`/photos/${id}`)
}

export async function fetchPhotoMap(bbox: [number, number, number, number]): Promise<PhotoMarker[]> {
  return (await api.get<{ data: PhotoMarker[] }>('/photos/map', { params: { bbox: bbox.map((v) => v.toFixed(6)).join(',') } })).data.data
}
