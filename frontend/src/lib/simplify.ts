/**
 * Fewer corners for a shape being edited: corners that barely change the outline are dropped
 * (Douglas–Peucker, in metres on the ground). Corners that must stay, e.g. those on a
 * neighbour's edge, are kept, so shared edges still match.
 */
import type { MultiPolygon, Polygon, Position } from 'geojson'

type Shape = Polygon | MultiPolygon
type XY = [number, number]

/** Metres per degree of latitude, and of longitude at the equator. */
const M_LAT = 110_574
const M_LNG = 111_320

/** Corners in the shape, not counting each ring's closing point. */
export function cornerCount(shape: Shape): number {
  const polys = shape.type === 'Polygon' ? [shape.coordinates] : shape.coordinates
  return polys.reduce((n, rings) => n + rings.reduce((m, r) => m + Math.max(0, r.length - 1), 0), 0)
}

/**
 * The shape with corners within `tolerance` metres of the simplified outline removed.
 * `keep` marks corners that must stay. A ring that would fall below three corners, or cross
 * itself, is left as it was.
 */
export function simplifyShape(shape: Shape, tolerance: number, keep: (p: Position) => boolean = () => false): Shape {
  const ring = (r: Position[]) => simplifyRing(r, tolerance, keep)
  if (shape.type === 'Polygon') return { type: 'Polygon', coordinates: shape.coordinates.map(ring) }
  return { type: 'MultiPolygon', coordinates: shape.coordinates.map((rings) => rings.map(ring)) }
}

function simplifyRing(ring: Position[], tolerance: number, keep: (p: Position) => boolean): Position[] {
  const pts = ring.slice(0, -1)
  const n = pts.length
  if (n <= 3 || tolerance <= 0) return ring
  const lat0 = pts.reduce((s, p) => s + p[1]!, 0) / n
  const kx = M_LNG * Math.cos((lat0 * Math.PI) / 180)
  const xy: XY[] = pts.map((p) => [p[0]! * kx, p[1]! * M_LAT])

  // Anchors split the ring into open paths: corners that must stay, else the first corner and
  // the corner farthest from it.
  let anchors = pts.map((p, i) => (keep(p) ? i : -1)).filter((i) => i >= 0)
  if (anchors.length < 2) {
    const from = anchors[0] ?? 0
    let far = from
    let best = -1
    xy.forEach((q, i) => {
      const d = (q[0] - xy[from]![0]) ** 2 + (q[1] - xy[from]![1]) ** 2
      if (d > best) [best, far] = [d, i]
    })
    anchors = [...new Set([from, far])].sort((a, b) => a - b)
  }
  if (anchors.length < 2) return ring

  const kept = new Set(anchors)
  for (let k = 0; k < anchors.length; k++) {
    const a = anchors[k]!
    const b = anchors[(k + 1) % anchors.length]!
    const path: number[] = []
    for (let i = a; ; i = (i + 1) % n) {
      path.push(i)
      if (i === b && path.length > 1) break
    }
    douglasPeucker(path, xy, tolerance, kept)
  }

  const order = [...kept].sort((a, b) => a - b)
  if (order.length < 3 || order.length === n) return ring
  const out = order.map((i) => pts[i]!)
  if (crossesItself(order.map((i) => xy[i]!))) return ring
  return [...out, out[0]!]
}

function douglasPeucker(path: number[], xy: XY[], tolerance: number, kept: Set<number>) {
  const stack: [number, number][] = [[0, path.length - 1]]
  while (stack.length) {
    const [s, e] = stack.pop()!
    if (e - s < 2) continue
    let worst = -1
    let at = -1
    for (let i = s + 1; i < e; i++) {
      const d = segmentDistance(xy[path[i]!]!, xy[path[s]!]!, xy[path[e]!]!)
      if (d > worst) [worst, at] = [d, i]
    }
    if (worst > tolerance) {
      kept.add(path[at]!)
      stack.push([s, at], [at, e])
    }
  }
}

function segmentDistance(p: XY, a: XY, b: XY): number {
  const dx = b[0] - a[0]
  const dy = b[1] - a[1]
  const len = dx * dx + dy * dy
  const t = len ? Math.max(0, Math.min(1, ((p[0] - a[0]) * dx + (p[1] - a[1]) * dy) / len)) : 0
  return Math.hypot(p[0] - a[0] - t * dx, p[1] - a[1] - t * dy)
}

/** Whether any two edges of the closed ring cross (edges sharing a corner are not compared). */
function crossesItself(ring: XY[]): boolean {
  const n = ring.length
  const cross = (o: XY, a: XY, b: XY) => (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0])
  for (let i = 0; i < n; i++) {
    const [a, b] = [ring[i]!, ring[(i + 1) % n]!]
    for (let j = i + 2; j < n; j++) {
      if (i === 0 && j === n - 1) continue
      const [c, d] = [ring[j]!, ring[(j + 1) % n]!]
      if (cross(a, b, c) * cross(a, b, d) < 0 && cross(c, d, a) * cross(c, d, b) < 0) return true
    }
  }
  return false
}

/**
 * A `keep` test for corners lying on (within `metres` of) the edges of other shapes, e.g.
 * neighbouring barangays or parcels.
 */
export function onEdgesOf(shapes: Shape[], metres = 0.3): (p: Position) => boolean {
  const segs: [Position, Position][] = []
  for (const s of shapes) {
    const polys = s.type === 'Polygon' ? [s.coordinates] : s.coordinates
    for (const rings of polys) for (const r of rings) for (let i = 1; i < r.length; i++) segs.push([r[i - 1]!, r[i]!])
  }
  if (!segs.length) return () => false
  return (p) => {
    const kx = M_LNG * Math.cos((p[1]! * Math.PI) / 180)
    const at = (q: Position): XY => [(q[0]! - p[0]!) * kx, (q[1]! - p[1]!) * M_LAT]
    const near = metres + 1
    for (const [a, b] of segs) {
      const [pa, pb] = [at(a), at(b)]
      // Quick reject: both ends well off to one side.
      if ((pa[0] > near && pb[0] > near) || (pa[0] < -near && pb[0] < -near) || (pa[1] > near && pb[1] > near) || (pa[1] < -near && pb[1] < -near)) continue
      if (segmentDistance([0, 0], pa, pb) <= metres) return true
    }
    return false
  }
}
