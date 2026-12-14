/**
 * The Buildings layer of the tax map (plan Day 58): footprints and points coloured by type,
 * fetched for the map view from zoom 16 in, and clickable to open the building's parcel.
 */
import L from 'leaflet'
import { computed, ref, watch } from 'vue'
import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { BUILDING_MIN_ZOOM, fetchBuildingMap, kindColor, type BuildingMap } from '@/lib/buildings'

/** Map views are widened and rounded to this grid (degrees, about 220 m), so small pans reuse the last fetch. */
const GRID = 0.002

export function useBuildingLayer(opts: {
  isOn: () => boolean
  /** A building not to draw: the one being reshaped. */
  hiddenId: () => number | null
  /** Clicks open the building only while the map is in its plain select mode. */
  clickable: () => boolean
  onPick: (buildingId: number, parcelId: number) => void
}) {
  let map: L.Map | null = null
  let renderer: L.Renderer | null = null
  const group = L.layerGroup()
  const bbox = ref<[number, number, number, number] | null>(null)
  const zoomedOut = ref(false)

  const query = useQuery({
    queryKey: computed(() => ['buildings', 'map', bbox.value]),
    queryFn: () => fetchBuildingMap(bbox.value!),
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

  function draw(data: BuildingMap | undefined) {
    group.clearLayers()
    if (!data || !map) return
    const hidden = opts.hiddenId()
    L.geoJSON(data, {
      filter: (f) => f.properties.id !== hidden,
      style: (f) => {
        const c = kindColor(f?.properties.kind ?? 'other')
        return { color: c, weight: 1.5, fillColor: c, fillOpacity: 0.45, pane: 'buildings', renderer: renderer! } as L.PathOptions
      },
      pointToLayer: (f, ll) => {
        const c = kindColor(f.properties.kind)
        return L.circleMarker(ll, { radius: 5, color: '#fff', weight: 1.5, fillColor: c, fillOpacity: 1, pane: 'buildings', renderer: renderer! })
      },
      onEachFeature: (f, layer) => {
        const p = f.properties
        const floors = p.floors ? ` · ${p.floors} ${p.floors === 1 ? 'floor' : 'floors'}` : ''
        layer.bindTooltip(`${escape(p.label ?? kindName(p.kind))}${floors}`, { sticky: true, direction: 'top', opacity: 0.95 })
        layer.on('click', (e: L.LeafletMouseEvent) => {
          if (!opts.clickable()) return // let drawing tools have the click
          L.DomEvent.stopPropagation(e)
          opts.onPick(p.id, p.parcel_id)
        })
      },
    }).addTo(group)
  }
  watch(() => query.data.value, draw)

  function attach(m: L.Map) {
    map = m
    // Above the parcels, below the drawing tools. SVG, so the parcels' canvas under it still gets clicks.
    m.createPane('buildings').style.zIndex = '420'
    renderer = L.svg({ pane: 'buildings' })
    m.on('moveend', update)
    update()
  }

  return {
    attach,
    update,
    redraw: () => draw(query.data.value),
    zoomedOut,
    truncated: computed(() => !!query.data.value?.truncated && bbox.value !== null),
    count: computed(() => (bbox.value ? (query.data.value?.features.length ?? 0) : 0)),
  }
}

const NAMES: Record<string, string> = { mixed_use: 'Mixed use', accessory: 'Accessory' }
const kindName = (k: string) => NAMES[k] ?? k.charAt(0).toUpperCase() + k.slice(1)
const escape = (s: string) => s.replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`)
