/** The dashboard (plan Day 73), the role table (Day 74) and the parcel inventory (Day 75). */
import { api } from '@/lib/api'

export interface Dashboard {
  parcels: { active: number; mapped: number; without_pin: number; retired: number; assessed: number }
  owners: number
  buildings: number
  machinery: number
  businesses: { open: number; linked: number }
  documents: number
  quality: { overlaps: number; area_mismatch: number; duplicate_owners: number; checked_at: string }
  /** Null for those who may not read the audit log. */
  activity: Array<{ id: number; what: string; fields: number | null; who: string; when: string | null; parcel_id: number | null }> | null
}

export interface InventoryRow {
  id?: number
  name: string
  psgc_code: string | null
  by_class: Record<string, number>
  parcels: number
  mapped: number
  with_pin: number
  mapped_area_sqm: number
  titled_area_sqm: number
  buildings: number
  businesses: number
}
export interface Inventory {
  classes: Array<{ code: string; name: string }>
  rows: InventoryRow[]
  totals: Omit<InventoryRow, 'name' | 'psgc_code' | 'id'>
  generated_at: string
}

export interface RoleTable {
  roles: Array<{ value: string; label: string; description: string }>
  permissions: Array<{ value: string; label: string; roles: string[] }>
}

export async function fetchDashboard(): Promise<Dashboard> {
  return (await api.get<{ data: Dashboard }>('/dashboard')).data.data
}

export async function fetchInventory(): Promise<Inventory> {
  return (await api.get<{ data: Inventory }>('/reports/inventory')).data.data
}

/** The inventory workbook downloads through the browser, with the session cookie. */
export const INVENTORY_XLSX = '/api/reports/inventory/export'

export async function fetchRoles(): Promise<RoleTable> {
  return (await api.get<{ data: RoleTable }>('/roles')).data.data
}

export const hectares = (sqm: number) => (sqm / 10000).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })

/** “3 minutes ago”, “yesterday”, or a date. */
export function ago(iso: string | null): string {
  if (!iso) return ''
  const s = (Date.now() - new Date(iso).getTime()) / 1000
  const rtf = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' })
  if (s < 60) return 'just now'
  if (s < 3600) return rtf.format(-Math.round(s / 60), 'minute')
  if (s < 86400) return rtf.format(-Math.round(s / 3600), 'hour')
  if (s < 7 * 86400) return rtf.format(-Math.round(s / 86400), 'day')
  return new Date(iso).toLocaleDateString(undefined, { dateStyle: 'medium' })
}
