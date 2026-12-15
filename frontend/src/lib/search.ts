/** One search across parcels, owners, buildings and businesses (plan Day 72). */
import { api } from '@/lib/api'

interface Group<T> {
  count: number
  more: boolean
  items: T[]
}
export interface SearchResults {
  q: string
  parcels: Group<{ id: number; pin: string | null; lot_no: string | null; block_no: string | null; title_no: string | null; owner: string | null; barangay: string | null; retired: boolean }>
  owners: Group<{ id: number; name: string; tin: string | null; parcels: number }>
  buildings: Group<{ id: number; label: string | null; kind: string; parcel_id: number; pin: string | null }>
  businesses: Group<{ id: number; name: string; owner_name: string | null; bpls_id: string | null; address: string | null; permit_status: string; parcel_id: number | null; pin: string | null }>
}

export async function searchAll(q: string, limit = 8): Promise<SearchResults> {
  return (await api.get<{ data: SearchResults }>('/search', { params: { q, limit } })).data.data
}
