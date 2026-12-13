/**
 * Deciding when the tax map must load parcels again (plan Day 21). The map asks the server for
 * the visible area plus a margin, so small pans and zooming out need no new request.
 */

/** West, south, east, north in degrees (WGS 84). */
export type Box = [number, number, number, number]

/**
 * Below this zoom level the map shows barangays only. At 17 a 20 × 25 m lot is about 17 × 21
 * pixels; further out a dense barangay is thousands of parcels too small to tell apart, and
 * too slow to download on a weak connection (plan Day 25 measurements, docs/performance.md).
 */
export const MIN_PARCEL_ZOOM = 17
/** From this zoom level up the server sends shapes as drawn (ParcelMapController::FULL_DETAIL_ZOOM). */
export const FULL_DETAIL_ZOOM = 19

export interface Loaded {
  box: Box
  zoom: number
}

/**
 * The box grown by `margin` of its width and height on every side, so small pans need no new
 * request. Kept small: every extra parcel is download time on a slow connection.
 */
export const LOAD_MARGIN = 0.1
export function padBox([w, s, e, n]: Box, margin = LOAD_MARGIN): Box {
  const dx = (e - w) * margin
  const dy = (n - s) * margin
  return [Math.max(-180, w - dx), Math.max(-90, s - dy), Math.min(180, e + dx), Math.min(90, n + dy)]
}

export function contains(outer: Box, inner: Box): boolean {
  return inner[0] >= outer[0] && inner[1] >= outer[1] && inner[2] <= outer[2] && inner[3] <= outer[3]
}

/**
 * Whether the view needs a new request: it left the loaded area, or the user zoomed in past
 * the detail that was loaded (zoomed-out shapes are simplified). Zooming out within the loaded
 * area needs nothing.
 */
export function needsLoad(loaded: Loaded | null, view: Box, zoom: number): boolean {
  if (zoom < MIN_PARCEL_ZOOM) return false
  if (!loaded) return true
  if (Math.min(Math.floor(zoom), FULL_DETAIL_ZOOM) > Math.min(loaded.zoom, FULL_DETAIL_ZOOM)) return true
  return !contains(loaded.box, view)
}

/** The bbox query value: minLng,minLat,maxLng,maxLat to 6 decimals (about 10 cm). */
export const boxParam = (b: Box) => b.map((v) => v.toFixed(6)).join(',')
