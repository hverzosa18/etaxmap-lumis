import { describe, expect, it } from 'vitest'
import { areaSqm, formatPin, type LatLng } from '../reference'

describe('formatPin', () => {
  it('zero-pads every segment of the land PIN', () => {
    expect(formatPin({ province: 28, municipality: 9, barangay: 12, section: 5, parcel: 4 })).toBe('028-09-012-05-004')
  })
})

describe('areaSqm', () => {
  it('measures a ~100 m square in Rizal within 1%', () => {
    const [lat, lng] = [14.6512, 121.1023]
    const dLat = 100 / 110_574
    const dLng = 100 / (111_320 * Math.cos((lat * Math.PI) / 180))
    const ring: LatLng[] = [
      [lat, lng],
      [lat, lng + dLng],
      [lat + dLat, lng + dLng],
      [lat + dLat, lng],
    ]
    expect(areaSqm(ring)).toBeGreaterThan(9_900)
    expect(areaSqm(ring)).toBeLessThan(10_100)
  })

  it('returns 0 for fewer than three points', () => {
    expect(areaSqm([[14.6, 121.1]])).toBe(0)
  })
})
