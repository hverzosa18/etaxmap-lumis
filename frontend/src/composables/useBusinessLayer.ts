/**
 * The Businesses layer of the tax map (plan Day 67): a dot per business, coloured by category,
 * at its GPS position or the middle of its building or parcel, from zoom 16 in.
 */
import L from 'leaflet'
import { computed, ref, watch } from 'vue'
import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { BUILDING_MIN_ZOOM } from '@/lib/buildings'
import { businessColor, fetchBusinessMap, type BusinessMarker } from '@/lib/businesses'

const GRID = 0.002

export function useBusinessLayer(opts: { isOn: () => boolean; clickable: () => boolean; onPick: (b: BusinessMarker) => void }) {
  let map: L.Map | null = null
  let renderer: L.Renderer | null = null
  const group = L.layerGroup()
  const bbox = ref<[number, number, number, number] | null>(null)
  const zoomedOut = ref(false)
  const query = useQuery({
    queryKey: computed(() => ['businesses', 'map', bbox.value]),
    queryFn: () => fetchBusinessMap(bbox.value!),
    enabled: computed(() => bbox.value !== null),
    staleTime: 30_000,
    placeholderData: keepPreviousData,
  })

  function update() {
    if (!map) return
    const on = opts.isOn()
    zoomedOut.value = on && map.getZoom() < BUILDING_MIN_ZOOM
    if (!on || zoomedOut.value) {
      if (map.hasLayer(group)) map.removeLayer(group)
      bbox.value = null
      return
    }
    if (!map.hasLayer(group)) group.addTo(map)
    const b = map.getBounds().pad(0.25)
    const next: [number, number, number, number] = [
      Math.floor(b.getWest() / GRID) * GRID,
      Math.floor(b.getSouth() / GRID) * GRID,
      Math.ceil(b.getEast() / GRID) * GRID,
      Math.ceil(b.getNorth() / GRID) * GRID,
    ]
    if (!bbox.value || next.some((v, i) => Math.abs(v - bbox.value![i]!) > 1e-9)) bbox.value = next
  }

  function draw(data: BusinessMarker[] | undefined) {
    group.clearLayers()
    for (const b of data ?? []) {
      const c = businessColor(b.kind)
      const m = L.circleMarker([b.lat, b.lng], {
        radius: 6, color: '#fff', weight: 2, fillColor: c, fillOpacity: b.permit_status === 'expired' ? 0.45 : 1,
        dashArray: b.permit_status === 'expired' ? '2 2' : undefined, pane: 'buildings', renderer: renderer!, pmIgnore: true, snapIgnore: true,
      } as L.CircleMarkerOptions)
      m.bindTooltip(escape(b.name) + (b.permit_status === 'expired' ? ' <i>(permit expired)</i>' : ''), { direction: 'top', offset: [0, -6] })
      m.on('click', (e: L.LeafletMouseEvent) => {
        if (!opts.clickable()) return
        L.DomEvent.stopPropagation(e)
        opts.onPick(b)
      })
      group.addLayer(m)
    }
  }
  watch(() => query.data.value?.data, draw)

  function attach(m: L.Map) {
    map = m
    renderer = L.svg({ pane: 'buildings' })
    m.on('moveend', update)
    update()
  }

  return {
    attach,
    update,
    zoomedOut,
    truncated: computed(() => !!query.data.value?.truncated && bbox.value !== null),
    count: computed(() => (bbox.value ? (query.data.value?.data.length ?? 0) : 0)),
  }
}

const escape = (s: string) => s.replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`)
