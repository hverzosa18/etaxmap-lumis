import { describe, expect, it } from 'vitest'
import { reactive } from 'vue'
import { plainCopy } from '@/lib/copy'

describe('plainCopy', () => {
  it('copies reactive data, which structuredClone cannot', () => {
    const source = reactive({ separator: '-', segments: [{ key: 'parcel', length: 3 }] })
    expect(() => structuredClone(source)).toThrow('could not be cloned')

    const copy = plainCopy(source)
    expect(copy).toEqual({ separator: '-', segments: [{ key: 'parcel', length: 3 }] })

    copy.segments[0]!.length = 4
    expect(source.segments[0]!.length).toBe(3)
  })
})
