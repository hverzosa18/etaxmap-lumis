/** Businesses and the BPLS (plan Days 66-69). */
import { api } from '@/lib/api'
import type { Option } from '@/lib/buildings'

export interface ApiBusiness {
  id: number
  parcel_id: number | null
  pin: string | null
  building_id: number | null
  building: string | null
  bpls_id: string | null
  name: string
  owner_name: string | null
  tin: string | null
  line_of_business: string | null
  kind: string
  address: string | null
  permit_no: string | null
  permit_year: number | null
  permit_status: 'active' | 'expired' | 'closed'
  employees: number | null
  capital: number | null
  gross_sales: number | null
  registered_on: string | null
  remarks: string | null
  location: { lat: number; lng: number } | null
  parcel_link: 'pin' | 'location' | 'manual' | null
  source: 'manual' | 'file' | 'api'
  synced_at: string | null
  version: number
  updated_at: string | null
}

export type BusinessFields = Partial<
  Pick<
    ApiBusiness,
    'bpls_id' | 'name' | 'owner_name' | 'tin' | 'line_of_business' | 'kind' | 'address' | 'permit_no' | 'permit_year' | 'permit_status' | 'employees' | 'capital' | 'gross_sales' | 'registered_on' | 'remarks' | 'building_id' | 'parcel_id'
  >
>

export interface BusinessOptions {
  kinds: Option[]
  statuses: Option[]
  unlinked: number
}

export interface BusinessMarker {
  id: number
  parcel_id: number | null
  name: string
  kind: string
  permit_status: string
  lat: number
  lng: number
}

export interface BplsImportResult {
  records: number
  created: number
  updated: number
  unchanged: number
  saved: boolean
  on_parcels: number
  not_on_parcels: number
  errors: Array<{ row: number; field: string | null; message: string }>
  more_errors: number
  unlinked: Array<{ row: number; bpls_id: string | null; name: string; address: string | null }>
  unknown_columns: string[]
}

export interface IntegrationKey {
  id: number
  name: string
  made_by: string | null
  created_at: string | null
  last_used_at: string | null
  expires_at: string | null
}

export const BUSINESS_COLORS: Record<string, string> = {
  retail: '#7B3FA0',
  wholesale: '#5925DC',
  food: '#C4320A',
  services: '#1F5FAD',
  manufacturing: '#4E5BA6',
  financial: '#107569',
  real_estate: '#9E165F',
  other: '#475467',
}
export const businessColor = (kind: string) => BUSINESS_COLORS[kind] ?? BUSINESS_COLORS.other!

export async function fetchBusinessOptions(): Promise<BusinessOptions> {
  return (await api.get<{ data: BusinessOptions }>('/businesses/options')).data.data
}

export async function listBusinesses(parcelId: number): Promise<ApiBusiness[]> {
  return (await api.get<{ data: ApiBusiness[] }>(`/parcels/${parcelId}/businesses`)).data.data
}

export async function searchBusinesses(q: string, unlinked: boolean): Promise<{ data: ApiBusiness[]; meta: { total: number } }> {
  return (await api.get<{ data: ApiBusiness[]; meta: { total: number } }>('/businesses', { params: { q: q || undefined, unlinked: unlinked ? 1 : undefined } })).data
}

export async function createBusiness(parcelId: number, fields: BusinessFields): Promise<ApiBusiness> {
  return (await api.post<{ data: ApiBusiness }>(`/parcels/${parcelId}/businesses`, fields)).data.data
}

export async function updateBusiness(id: number, version: number, fields: BusinessFields): Promise<ApiBusiness> {
  return (await api.patch<{ data: ApiBusiness }>(`/businesses/${id}`, { ...fields, version })).data.data
}

export async function deleteBusiness(id: number): Promise<void> {
  await api.delete(`/businesses/${id}`)
}

export async function fetchBusinessMap(bbox: [number, number, number, number]): Promise<{ truncated: boolean; data: BusinessMarker[] }> {
  return (await api.get<{ truncated: boolean; data: BusinessMarker[] }>('/businesses/map', { params: { bbox: bbox.map((v) => v.toFixed(6)).join(',') } })).data
}

export async function importBusinesses(file: File, save: boolean): Promise<BplsImportResult> {
  const form = new FormData()
  form.append('file', file)
  form.append('save', save ? '1' : '0')
  return (await api.post<{ data: BplsImportResult }>('/businesses/import', form)).data.data
}

export async function listIntegrationKeys(): Promise<IntegrationKey[]> {
  return (await api.get<{ data: IntegrationKey[] }>('/lgu/integration-keys')).data.data
}

export async function createIntegrationKey(name: string, expiresInDays: number): Promise<IntegrationKey & { key: string }> {
  return (await api.post<{ data: IntegrationKey & { key: string } }>('/lgu/integration-keys', { name, expires_in_days: expiresInDays })).data.data
}

export async function revokeIntegrationKey(id: number): Promise<void> {
  await api.delete(`/lgu/integration-keys/${id}`)
}

export const BPLS_COLUMNS = ['Business ID', 'Business name', 'Owner', 'TIN', 'Line of business', 'Category', 'Address', 'Permit no', 'Permit year', 'Status', 'Employees', 'Capital', 'Gross sales', 'Date registered', 'PIN', 'Latitude', 'Longitude', 'Remarks']
export const BPLS_EXAMPLE = ['BIN-2026-00123', 'Greenhills Bakery', 'Ana Reyes', '123-456-789-000', 'Bakery', 'Food', '12 Ortigas Ave, Greenhills', 'MP-2026-0456', '2026', 'Renewed', '8', '500000', '1250000', '2019-03-04', '116-02-021-01-020', '', '', '']
