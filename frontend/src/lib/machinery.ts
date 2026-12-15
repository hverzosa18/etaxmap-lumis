/** Machinery on parcels (plan Days 61-64). */
import { api } from '@/lib/api'
import type { Option } from '@/lib/buildings'

export interface DepreciationSettings {
  rate: number
  floor: number
  from_code: boolean
}

export interface Valuation extends DepreciationSettings {
  original_cost: number
  years_used: number
  depreciation_percent: number
  remaining_percent: number
  value: number
  floor_reached: boolean
  as_of: string
}

export interface ApiMachinery {
  id: number
  parcel_id: number
  building_id: number | null
  building: string | null
  name: string
  kind: string
  brand: string | null
  model: string | null
  serial_no: string | null
  capacity: string | null
  date_acquired: string | null
  date_operated: string | null
  acquisition_cost: number
  freight_cost: number
  installation_cost: number
  other_cost: number
  useful_life_years: number | null
  condition: string | null
  status: string
  remarks: string | null
  valuation: Valuation
  schedule: Array<{ year: number; years_used: number; remaining_percent: number; value: number }> | null
  version: number
  updated_at: string | null
}

export type MachineryFields = Partial<Omit<ApiMachinery, 'id' | 'parcel_id' | 'building' | 'valuation' | 'schedule' | 'version' | 'updated_at'>>

export interface MachineryOptions {
  kinds: Option[]
  statuses: Option[]
  conditions: Option[]
  depreciation: DepreciationSettings
}

export interface ImportResult {
  rows: number
  saved: number
  errors: Array<{ row: number; field: string | null; message: string }>
  more_errors: number
  columns: string[]
  unknown_columns: string[]
  preview: Array<{ row: number; pin: string; name: string; kind: string; acquisition_cost: number }>
}

export const peso = (v: number) => `₱${v.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

export async function fetchMachineryOptions(): Promise<MachineryOptions> {
  return (await api.get<{ data: MachineryOptions }>('/machinery/options')).data.data
}

export async function listMachinery(parcelId: number): Promise<ApiMachinery[]> {
  return (await api.get<{ data: ApiMachinery[] }>(`/parcels/${parcelId}/machinery`)).data.data
}

export async function fetchMachinery(id: number): Promise<ApiMachinery> {
  return (await api.get<{ data: ApiMachinery }>(`/machinery/${id}`)).data.data
}

export async function createMachinery(parcelId: number, fields: MachineryFields): Promise<ApiMachinery> {
  return (await api.post<{ data: ApiMachinery }>(`/parcels/${parcelId}/machinery`, fields)).data.data
}

export async function updateMachinery(id: number, version: number, fields: MachineryFields): Promise<ApiMachinery> {
  return (await api.patch<{ data: ApiMachinery }>(`/machinery/${id}`, { ...fields, version })).data.data
}

export async function deleteMachinery(id: number): Promise<void> {
  await api.delete(`/machinery/${id}`)
}

export async function importMachinery(file: File, save: boolean): Promise<ImportResult> {
  const form = new FormData()
  form.append('file', file)
  form.append('save', save ? '1' : '0')
  return (await api.post<{ data: ImportResult }>('/machinery/import', form)).data.data
}

/** The columns the import reads, for the template. */
export const IMPORT_COLUMNS = [
  'PIN', 'Building', 'Name', 'Type', 'Brand', 'Model', 'Serial no', 'Capacity', 'Date acquired', 'Date operated',
  'Acquisition cost', 'Freight cost', 'Installation cost', 'Other cost', 'Useful life years', 'Condition', 'Status', 'Remarks',
]
export const IMPORT_EXAMPLE = [
  '116-02-021-01-020', 'Plant 1', 'Diesel generator', 'Power', 'Cummins', 'C500 D5', 'SN-48213', '500 kVA', '2019-05-31', '2019-06-15',
  '2500000', '25000', '120000', '0', '20', 'Good', 'In use', '',
]
