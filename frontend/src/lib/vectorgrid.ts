import L from 'leaflet'

/**
 * Leaflet.VectorGrid (plan Day 49) extends the global `L`, which a bundled app does not have:
 * set it, then load the plugin once.
 */
let loading: Promise<typeof L> | undefined
export function loadVectorGrid(): Promise<typeof L> {
  loading ??= (async () => {
    ;(globalThis as { L?: typeof L }).L = L
    await import('leaflet.vectorgrid')
    return L
  })()
  return loading
}

/** Properties of a parcel in a vector tile (ParcelTiles on the server). */
export interface TileParcel {
  id: number
  has_pin: boolean
  classification: string | null
  assessment_status: 'draft' | 'unassessed' | 'for_appraisal' | 'assessed'
  tax_status?: 'paid' | 'unpaid' | 'delinquent' | null
}

/** Zoomed out further than this, the map shows boundaries only (ParcelTiles::MIN_ZOOM). */
export const MIN_TILE_ZOOM = 12
