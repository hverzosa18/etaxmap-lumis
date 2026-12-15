/** Parcel documents (plan Day 71). */
import { api } from '@/lib/api'
import type { Option } from '@/lib/buildings'

export interface ApiDocument {
  id: number
  parcel_id: number
  /** Set when the document belongs to a parcel this one was split or merged from. */
  from_pin: string | null
  kind: string
  kind_label: string
  title: string
  reference_no: string | null
  issued_on: string | null
  remarks: string | null
  original_name: string
  mime: string
  size: number
  url: string
  added_by: string | null
  created_at: string | null
}

export type DocumentFields = Partial<Pick<ApiDocument, 'kind' | 'title' | 'reference_no' | 'issued_on' | 'remarks'>>

export const DOCUMENT_TYPES = '.pdf,.jpg,.jpeg,.png,.tif,.tiff,.webp,.doc,.docx,.xls,.xlsx,.odt'
export const MAX_DOCUMENT_MB = 25

export async function listDocuments(parcelId: number): Promise<{ data: ApiDocument[]; meta: { kinds: Option[] } }> {
  return (await api.get<{ data: ApiDocument[]; meta: { kinds: Option[] } }>(`/parcels/${parcelId}/documents`)).data
}

export async function uploadDocument(parcelId: number, file: File, fields: DocumentFields, onProgress?: (pct: number) => void): Promise<ApiDocument> {
  const form = new FormData()
  form.append('file', file)
  for (const [k, v] of Object.entries(fields)) if (v !== null && v !== undefined && v !== '') form.append(k, String(v))
  const res = await api.post<{ data: ApiDocument }>(`/parcels/${parcelId}/documents`, form, {
    timeout: 300_000,
    onUploadProgress: (e) => e.total && onProgress?.(Math.round((e.loaded / e.total) * 100)),
  })
  return res.data.data
}

export async function updateDocument(id: number, fields: DocumentFields): Promise<ApiDocument> {
  return (await api.patch<{ data: ApiDocument }>(`/documents/${id}`, fields)).data.data
}

export async function deleteDocument(id: number): Promise<void> {
  await api.delete(`/documents/${id}`)
}

export function fileSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}
