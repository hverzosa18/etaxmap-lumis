import { describe, expect, it } from 'vitest'
import type { Polygon, Position } from 'geojson'
import { cornerCount, onEdgesOf, simplifyShape } from '../simplify'

/** About 1 m in degrees near San Juan. */
const M = 1 / 111_000

/** A 100 m square with extra corners along its south edge, each `wobble` metres off the line. */
function wobblySquare(wobble: number): Polygon {
  const [x, y] = [121.04, 14.6]
  const south: Position[] = [10, 20, 30, 40, 50, 60, 70, 80, 90].map((d, i) => [x + d * M, y + (i % 2 ? wobble : -wobble) * M])
  const ring: Position[] = [[x, y], ...south, [x + 100 * M, y], [x + 100 * M, y + 100 * M], [x, y + 100 * M], [x, y]]
  return { type: 'Polygon', coordinates: [ring] }
}

describe('simplifyShape', () => {
  it('drops corners closer to the outline than the tolerance and keeps the square', () => {
    const shape = wobblySquare(0.2)
    expect(cornerCount(shape)).toBe(13)
    const out = simplifyShape(shape, 0.5)
    expect(cornerCount(out)).toBe(4)
    expect(out.type).toBe('Polygon')
    const ring = (out as Polygon).coordinates[0]!
    expect(ring[0]).toEqual(ring.at(-1))
  })

  it('keeps corners that stand out more than the tolerance', () => {
    expect(cornerCount(simplifyShape(wobblySquare(2), 0.5))).toBe(13)
  })

  it('keeps corners that must stay, e.g. on a neighbour’s edge', () => {
    const shape = wobblySquare(0.2)
    const middle = shape.coordinates[0]![5]!
    const out = simplifyShape(shape, 0.5, (p) => p === middle)
    expect(cornerCount(out)).toBe(5)
    expect((out as Polygon).coordinates[0]).toContain(middle)
  })

  it('never leaves a ring with fewer than three corners', () => {
    const thin: Polygon = { type: 'Polygon', coordinates: [[[121, 14], [121 + 100 * M, 14], [121 + 100 * M, 14 + 0.1 * M], [121 + 50 * M, 14 + 0.2 * M], [121, 14]]] }
    expect(cornerCount(simplifyShape(thin, 5))).toBeGreaterThanOrEqual(3)
  })
})

describe('onEdgesOf', () => {
  it('finds corners on another shape’s edge', () => {
    const neighbour = wobblySquare(0)
    const keep = onEdgesOf([neighbour], 0.3)
    expect(keep([121.04 + 50 * M, 14.6])).toBe(true)
    expect(keep([121.04 + 50 * M, 14.6 + 5 * M])).toBe(false)
  })
})
