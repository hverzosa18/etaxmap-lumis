import { describe, expect, it } from 'vitest'
import type { Polygon } from 'geojson'
import { distance, formatArea, formatLength, lineLength, metresPerPixel, perimeter, polygonArea } from '../geometry'

/** A w × h metre rectangle in San Juan City, south-west corner at lng, lat. */
function rect(w: number, h: number, lng = 121.045, lat = 14.6): Polygon {
  const dLat = h / 111320
  const dLng = w / (111320 * Math.cos((lat * Math.PI) / 180))
  return { type: 'Polygon', coordinates: [[[lng, lat], [lng + dLng, lat], [lng + dLng, lat + dLat], [lng, lat + dLat], [lng, lat]]] }
}

describe('ground measurements', () => {
  it('measures distances', () => {
    // One degree of latitude is about 111.2 km.
    expect(distance([121, 14], [121, 15]) / 1000).toBeCloseTo(111.19, 1)
    expect(lineLength([[121.045, 14.6], [121.045, 14.6 + 25 / 111320], [121.045, 14.6 + 50 / 111320]])).toBeCloseTo(50, 0)
  })

  it('measures areas and perimeters of parcels', () => {
    expect(polygonArea(rect(20, 25))).toBeGreaterThan(497)
    expect(polygonArea(rect(20, 25))).toBeLessThan(503)
    expect(perimeter(rect(20, 25))).toBeCloseTo(90, 0)
  })

  it('takes holes out of the area', () => {
    const outer = rect(100, 100)
    const hole = rect(10, 10, 121.0452, 14.6002).coordinates[0]!
    const withHole: Polygon = { type: 'Polygon', coordinates: [outer.coordinates[0]!, hole] }
    expect(polygonArea(outer) - polygonArea(withHole)).toBeCloseTo(100, -1)
  })

  it('formats lengths and areas', () => {
    expect(formatLength(12.345)).toBe('12.35 m')
    expect(formatLength(1234)).toBe('1.23 km')
    expect(formatArea(480.256)).toBe('480.26 m²')
    expect(formatArea(12345)).toBe('12,345 m² (1.23 ha)')
  })

  it('knows how far a pixel reaches', () => {
    // About 0.29 m per pixel at zoom 19 in Manila.
    expect(metresPerPixel(14.6, 19)).toBeCloseTo(0.289, 2)
  })
})
