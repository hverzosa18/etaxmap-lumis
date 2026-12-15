import { useQuery } from '@tanstack/vue-query'
import { computed } from 'vue'
import type { Barangay } from '@/data/reference'
import { fetchBarangays } from '@/lib/api'

/** Barangays of the signed-in user's LGU, with inventory counts. */
export function useBarangays() {
  const query = useQuery({ queryKey: ['barangays'], queryFn: fetchBarangays, staleTime: 60_000 })
  const barangays = computed<Barangay[]>(() =>
    (query.data.value ?? []).map((b) => ({
      id: b.id,
      name: b.name,
      psgc: b.psgc_code ?? b.correspondence_code ?? '',
      parcels: b.parcels,
      noPin: b.parcels_without_pin,
      noGeometry: b.parcels_without_geometry,
      buildings: b.buildings,
      businesses: b.businesses,
      coverage: b.parcels ? Math.round(((b.parcels - b.parcels_without_geometry) / b.parcels) * 100) : 0,
      hasBoundary: b.has_boundary,
      boundarySource: b.boundary_source,
    })),
  )
  return { barangays, isLoading: query.isLoading, isError: query.isError }
}
