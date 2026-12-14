import { ref, watch } from 'vue'
import axios from 'axios'
import { checkShape, type ShapeCheck } from '@/lib/parcels'
import type { MapTools } from '@/composables/useMapTools'

/**
 * Checks the shape being drawn or edited for overlaps (plan Day 34) a moment after it stops
 * changing, and highlights them on the map. The server checks again on save.
 */
export function useShapeCheck(tools: MapTools, ignoreId: () => number | null = () => null) {
  const result = ref<ShapeCheck | null>(null)
  const checking = ref(false)
  let timer: ReturnType<typeof setTimeout> | undefined
  let inFlight: AbortController | undefined

  watch(
    () => tools.shape.value,
    (shape) => {
      clearTimeout(timer)
      inFlight?.abort()
      if (!shape) {
        result.value = null
        tools.showOverlaps(null)
        return
      }
      timer = setTimeout(async () => {
        inFlight = new AbortController()
        checking.value = true
        try {
          result.value = await checkShape(shape, ignoreId(), inFlight.signal)
          tools.showOverlaps(result.value.overlaps)
        } catch (e) {
          if (!axios.isCancel(e)) result.value = null
        } finally {
          checking.value = false
        }
      }, 350)
    },
    { immediate: true },
  )

  return { result, checking }
}
