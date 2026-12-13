/**
 * Reference data and helpers shared by the screens: domain types, the standard real property
 * classifications, map colours and formatting. No LGU records live here: parcels, barangays,
 * users and settings come from the API as each endpoint lands.
 */

export type ClassCode = 'R' | 'C' | 'I' | 'A' | 'S'
export type AssessStatus = 'Assessed' | 'For appraisal' | 'Unassessed' | 'Draft'
export type TaxStatus = 'Paid' | 'Unpaid' | 'Delinquent' | '—'
export type ColorBy = 'cls' | 'assess' | 'tax'
/** [latitude, longitude] in WGS84 (EPSG:4326). */
export type LatLng = [number, number]

export interface HistoryEntry {
  what: string
  who: string
  when: string
}

export interface Parcel {
  id: number
  pin: string | null
  section: number
  cls: ClassCode
  ring: LatLng[]
  owner: string
  lot: string
  assess: AssessStatus
  tax: TaxStatus
  titledArea: number | null
  buildings: number
  version: number
  history: HistoryEntry[]
}

/** Barangay as listed on the dashboard and in LGU settings. */
export interface Barangay {
  id: number
  name: string
  psgc: string
  parcels: number
  noPin: number
  noGeometry: number
  buildings: number
  coverage: number
  /** Whether the barangay boundary has been uploaded. */
  hasBoundary: boolean
}

/** Profile of the signed-in user's LGU. Null fields are not yet configured. */
export interface LguProfile {
  name: string | null
  type: string | null
  province: string | null
  region: string | null
  psgc: string | null
  office: string | null
  smv: string | null
  fiscalYear: number
  /** Temporary link to the uploaded logo. */
  logoUrl: string | null
}

/**
 * Standard real property classifications and their default map colours.
 * Unit values and assessment levels are not defaults: they come from each LGU's SMV ordinance.
 */
export const CLASSIFICATIONS: Record<ClassCode, { name: string; color: string }> = {
  R: { name: 'Residential', color: '#F6E7A6' },
  C: { name: 'Commercial', color: '#F2B6AE' },
  I: { name: 'Industrial', color: '#D6C6EC' },
  A: { name: 'Agricultural', color: '#CFE6C2' },
  S: { name: 'Special', color: '#BFD8F0' },
}

export const STATUS_COLORS = {
  assess: {
    Assessed: '#BFE3C9',
    'For appraisal': '#FFE2A8',
    Unassessed: '#F3C0BA',
    Draft: '#E2E5EA',
  } satisfies Record<AssessStatus, string>,
  tax: {
    Paid: '#BFD8F0',
    Unpaid: '#FFE2A8',
    Delinquent: '#F3C0BA',
    '—': '#E2E5EA',
  } satisfies Record<TaxStatus, string>,
}

/** Default map view before an LGU's boundary is loaded: Rizal province. */
export const DEFAULT_MAP_VIEW = { center: [14.6, 121.25] as LatLng, zoom: 11 }

// ---------------------------------------------------------------- helpers

export const pad = (n: number, len: number) => String(n).padStart(len, '0')

/** Builds a land PIN: province-municipality-barangay-section-parcel, e.g. 028-09-012-05-004. */
export const formatPin = (parts: {
  province: number
  municipality: number
  barangay: number
  section: number
  parcel: number
}) =>
  [pad(parts.province, 3), pad(parts.municipality, 2), pad(parts.barangay, 3), pad(parts.section, 2), pad(parts.parcel, 3)].join('-')

export const formatNumber = (n: number) => Math.round(n).toLocaleString('en-US')

/**
 * Approximate area in m² of a small WGS84 ring (local equirectangular projection).
 * Good to well under 1% at parcel scale; the server computes the official area in UTM 51N.
 */
export function areaSqm(ring: LatLng[]): number {
  if (ring.length < 3) return 0
  const lat0 = (ring.reduce((s, p) => s + p[0], 0) / ring.length) * (Math.PI / 180)
  const mLat = 110_574
  const mLng = 111_320 * Math.cos(lat0)
  let a = 0
  for (let i = 0; i < ring.length; i++) {
    const [y1, x1] = ring[i]!
    const [y2, x2] = ring[(i + 1) % ring.length]!
    a += x1 * mLng * (y2 * mLat) - x2 * mLng * (y1 * mLat)
  }
  return Math.abs(a / 2)
}

export function centroid(ring: LatLng[]): LatLng {
  return [ring.reduce((s, p) => s + p[0], 0) / ring.length, ring.reduce((s, p) => s + p[1], 0) / ring.length]
}
