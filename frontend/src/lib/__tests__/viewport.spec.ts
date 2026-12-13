import { describe, expect, it } from 'vitest'
import { boxParam, contains, needsLoad, padBox, type Box } from '@/lib/viewport'

const view: Box = [121.04, 14.59, 121.05, 14.6]

describe('viewport loading', () => {
  it('loads nothing while zoomed out to barangay level', () => {
    expect(needsLoad(null, view, 16.75)).toBe(false)
    expect(needsLoad(null, view, 17)).toBe(true)
  })

  it('reuses what was loaded for small pans and zooming out', () => {
    const loaded = { box: padBox(view), zoom: 18 }
    expect(contains(loaded.box, view)).toBe(true)
    expect(needsLoad(loaded, [121.0405, 14.5905, 121.0505, 14.6005], 18)).toBe(false)
    expect(needsLoad(loaded, view, 17)).toBe(false)
  })

  it('reloads when the view leaves the loaded area', () => {
    expect(needsLoad({ box: padBox(view), zoom: 17 }, [121.06, 14.59, 121.07, 14.6], 17)).toBe(true)
  })

  it('reloads for more detail when zooming in, until shapes are sent in full', () => {
    expect(needsLoad({ box: padBox(view), zoom: 17 }, view, 18.5)).toBe(true)
    expect(needsLoad({ box: padBox(view), zoom: 19 }, view, 21)).toBe(false)
  })

  it('formats the bbox for the API', () => {
    expect(boxParam([121.0401234567, 14.59, 121.05, 14.6])).toBe('121.040123,14.590000,121.050000,14.600000')
    expect(padBox([-179.9, 0, 179.9, 1])[0]).toBe(-180)
  })
})
