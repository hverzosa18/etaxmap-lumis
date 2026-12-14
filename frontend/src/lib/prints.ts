import axios from 'axios'
import { api, errorMessage } from './api'
import type { ColorBy } from '@/data/reference'

/** Printed tax map sheets (plan Day 51): the server draws the view and Gotenberg makes the PDF. */
export type Paper = 'a4' | 'a3' | 'long' | 'letter'

export const PAPERS: Array<{ key: Paper; label: string }> = [
  { key: 'a3', label: 'A3' },
  { key: 'a4', label: 'A4' },
  { key: 'long', label: 'Long bond (8.5 × 13 in)' },
  { key: 'letter', label: 'Letter (8.5 × 11 in)' },
]

/** Standard scales (MapSheet::SCALES); null fits the view on screen. */
export const SCALES = [500, 1000, 1250, 2000, 2500, 4000, 5000, 10000, 12500, 20000, 25000, 50000]

export interface PrintRequest {
  bbox: [number, number, number, number]
  paper: Paper
  orientation: 'portrait' | 'landscape'
  scale: number | null
  color_by: ColorBy
  labels: boolean
  title: string
}

/** The PDF and its file name, from the Content-Disposition header. */
export async function printTaxMap(request: PrintRequest): Promise<{ blob: Blob; fileName: string }> {
  const res = await api.post<Blob>('/prints/tax-map', request, { responseType: 'blob', timeout: 120000 })
  const header = String(res.headers['content-disposition'] ?? '')
  const fileName = /filename="([^"]+)"/.exec(header)?.[1] ?? 'tax-map.pdf'
  return { blob: res.data, fileName }
}

/** A blob error body is JSON from Laravel: read it so the usual messages apply. */
export async function printErrorMessage(e: unknown): Promise<string> {
  if (axios.isAxiosError(e) && e.response?.data instanceof Blob) {
    try {
      e.response.data = JSON.parse(await e.response.data.text())
    } catch {
      /* not JSON: keep the status message */
    }
  }
  if (axios.isAxiosError(e) && e.response?.status === 503) {
    return String((e.response.data as { message?: string } | undefined)?.message ?? 'The PDF service is not answering. Try again in a minute.')
  }
  return errorMessage(e, 'The map could not be printed.')
}

export function saveBlob(blob: Blob, fileName: string) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = fileName
  document.body.append(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 10000)
}
