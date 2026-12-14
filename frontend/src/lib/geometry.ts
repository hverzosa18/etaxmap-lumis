/**
 * Lengths and areas on the ground, from longitude/latitude (plan Day 35). Accurate to well under
 * a percent at parcel and city scale, which is what a measure tool and a form need.
 */
import type { MultiPolygon, Polygon, Position } from 'geojson'

/** Mean Earth radius, metres (the same one Leaflet's distanceTo uses). */
const R = 6371000
/** WGS 84 semi-major axis, metres, for areas. */
const A = 6378137
const rad = (d: number) => (d * Math.PI) / 180
/** A GeoJSON position as [lng, lat]. */
const xy = (p: Position) => p as [number, number]

/** Great-circle distance between two [lng, lat] positions, in metres. */
export function distance(a: Position, b: Position): number {
  const [lng1, lat1] = xy(a)
  const [lng2, lat2] = xy(b)
  const dLat = rad(lat2 - lat1)
  const dLng = rad(lng2 - lng1)
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(rad(lat1)) * Math.cos(rad(lat2)) * Math.sin(dLng / 2) ** 2
  return 2 * R * Math.asin(Math.min(1, Math.sqrt(h)))
}

/** Length of a line through the positions, in metres. */
export function lineLength(points: Position[]): number {
  let total = 0
  for (let i = 1; i < points.length; i++) total += distance(points[i - 1]!, points[i]!)
  return total
}

/** Area enclosed by a ring (closed or not), in square metres. */
export function ringArea(ring: Position[]): number {
  const pts = ring.length > 1 && ring[0]![0] === ring.at(-1)![0] && ring[0]![1] === ring.at(-1)![1] ? ring.slice(0, -1) : ring
  if (pts.length < 3) return 0
  let sum = 0
  for (let i = 0; i < pts.length; i++) {
    const [lng1, lat1] = xy(pts[i]!)
    const [lng2, lat2] = xy(pts[(i + 1) % pts.length]!)
    sum += rad(lng2 - lng1) * (2 + Math.sin(rad(lat1)) + Math.sin(rad(lat2)))
  }
  return Math.abs((sum * A * A) / 2)
}

/** Area of a polygon or multipolygon, holes taken out, in square metres. */
export function polygonArea(geometry: Polygon | MultiPolygon): number {
  const polygons = geometry.type === 'Polygon' ? [geometry.coordinates] : geometry.coordinates
  return polygons.reduce((total, rings) => total + ringArea(rings[0] ?? []) - rings.slice(1).reduce((h, r) => h + ringArea(r), 0), 0)
}

/** Perimeter of the outer rings, in metres. */
export function perimeter(geometry: Polygon | MultiPolygon): number {
  const polygons = geometry.type === 'Polygon' ? [geometry.coordinates] : geometry.coordinates
  return polygons.reduce((total, rings) => {
    const ring = rings[0] ?? []
    const closed = ring.length && (ring[0]![0] !== ring.at(-1)![0] || ring[0]![1] !== ring.at(-1)![1]) ? [...ring, ring[0]!] : ring
    return total + lineLength(closed)
  }, 0)
}

const n = (v: number, digits: number) => v.toLocaleString(undefined, { minimumFractionDigits: digits, maximumFractionDigits: digits })

/** "12.34 m" or "1.23 km". */
export function formatLength(m: number): string {
  return m >= 1000 ? `${n(m / 1000, 2)} km` : `${n(m, 2)} m`
}

/** "480.25 m²", or with hectares once it is large: "12,345 m² (1.23 ha)". */
export function formatArea(sqm: number): string {
  return sqm >= 10000 ? `${n(sqm, 0)} m² (${n(sqm / 10000, 2)} ha)` : `${n(sqm, 2)} m²`
}

/** Metres covered by one screen pixel at a latitude and zoom (web mercator). */
export function metresPerPixel(lat: number, zoom: number): number {
  return (40075016.686 * Math.cos(rad(lat))) / 2 ** (zoom + 8)
}
