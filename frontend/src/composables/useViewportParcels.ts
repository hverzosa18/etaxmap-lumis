import { onBeforeUnmount, ref, shallowRef } from 'vue'
import type L from 'leaflet'
import { errorMessage } from '@/lib/api'
import { fetchParcelMap, type ParcelMap } from '@/lib/parcels'
import { MIN_PARCEL_ZOOM, needsLoad, padBox, type Box, type Loaded } from '@/lib/viewport'

/** Zoom levels of detail dropped in low-bandwidth mode. */
const COARSE_LEVELS = 2

/**
 * Parcels for the visible part of the map (plan Day 21). Loads after the map stops moving
 * (debounced), asks for the view plus a margin, cancels a request the user has moved away
 * from, and skips requests the loaded data already covers.
 */
export function useViewportParcels(delayMs = 250, coarse: () => boolean = () => false) {
  const data = shallowRef<ParcelMap | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)
  /** Zoomed out past the level where parcels are drawn. */
  const tooFar = ref(false)

  let map: L.Map | undefined
  let loaded: Loaded | null = null
  let timer: ReturnType<typeof setTimeout> | undefined
  let controller: AbortController | undefined

  const viewBox = (m: L.Map): Box => {
    const b = m.getBounds()
    return [b.getWest(), b.getSouth(), b.getEast(), b.getNorth()]
  }

  async function load(force = false) {
    if (!map) return
    const zoom = map.getZoom()
    const view = viewBox(map)
    tooFar.value = zoom < MIN_PARCEL_ZOOM
    if (tooFar.value) return
    if (!force && !needsLoad(loaded, view, zoom)) return

    controller?.abort()
    controller = new AbortController()
    const wanted: Loaded = { box: padBox(view), zoom: Math.floor(zoom) }
    loading.value = true
    try {
      // Low-bandwidth mode (plan Day 50) asks for shapes simplified as for two zoom levels
      // out: about a third of the coordinates, still accurate to a couple of screen pixels.
      // Saving and editing always load the full shape of one parcel.
      const detail = coarse() ? wanted.zoom - COARSE_LEVELS : wanted.zoom
      data.value = await fetchParcelMap(wanted.box, detail, controller.signal)
      loaded = wanted
      error.value = null
    } catch (e) {
      if ((e as { name?: string }).name === 'CanceledError') return
      error.value = errorMessage(e, 'Parcels could not be loaded. Move the map to try again.')
    } finally {
      loading.value = false
    }
  }

  const schedule = () => {
    clearTimeout(timer)
    timer = setTimeout(() => load(), delayMs)
  }

  /** Starts following the map's moves. */
  function attach(m: L.Map) {
    map = m
    m.on('moveend', schedule)
    load()
  }

  /** Loads the current view again, e.g. after a parcel was saved. */
  function refresh() {
    loaded = null
    return load(true)
  }

  onBeforeUnmount(() => {
    clearTimeout(timer)
    controller?.abort()
    map?.off('moveend', schedule)
  })

  return { data, loading, error, tooFar, attach, refresh }
}
