/**
 * Photo markers on the tax map (plan Day 60): where photos with a GPS position were taken,
 * from zoom 16 in. Hovering shows the thumbnail; clicking opens the parcel or building.
 */
import L from 'leaflet'
import { computed, ref, watch } from 'vue'
import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { BUILDING_MIN_ZOOM } from '@/lib/buildings'
import { fetchPhotoMap, type PhotoMarker } from '@/lib/photos'

const GRID = 0.002

export function usePhotoLayer(opts: { isOn: () => boolean; clickable: () => boolean; onPick: (p: PhotoMarker) => void }) {
  let map: L.Map | null = null
  const group = L.layerGroup()
  const bbox = ref<[number, number, number, number] | null>(null)
  const zoomedOut = ref(false)
  const query = useQuery({
    queryKey: computed(() => ['photos', 'map', bbox.value]),
    queryFn: () => fetchPhotoMap(bbox.value!),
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

  const icon = L.divIcon({ className: 'photo-pin', iconSize: [18, 18], html: '' })
  function draw(data: PhotoMarker[] | undefined) {
    group.clearLayers()
    for (const p of data ?? []) {
      const m = L.marker([p.lat, p.lng], { icon, keyboard: false, pmIgnore: true, snapIgnore: true } as L.MarkerOptions)
      const caption = p.caption ? `<span>${escape(p.caption)}</span>` : ''
      m.bindTooltip(`<img src="${p.thumb_url}" alt="" width="160" />${caption}`, { direction: 'top', className: 'photo-tip', offset: [0, -8] })
      m.on('click', (e: L.LeafletMouseEvent) => {
        if (!opts.clickable() || p.parcel_id === null) return
        L.DomEvent.stopPropagation(e)
        opts.onPick(p)
      })
      group.addLayer(m)
    }
  }
  watch(() => query.data.value, draw)

  function attach(m: L.Map) {
    map = m
    m.on('moveend', update)
    update()
  }

  return { attach, update, zoomedOut, count: computed(() => (bbox.value ? (query.data.value?.length ?? 0) : 0)) }
}

const escape = (s: string) => s.replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`)
