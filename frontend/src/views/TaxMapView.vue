<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import L from 'leaflet'
import type { Feature, MultiPolygon } from 'geojson'
import { useQuery } from '@tanstack/vue-query'
import { fetchBarangayBoundaries } from '@/lib/api'
import { useLgu } from '@/composables/useLgu'
import ParcelPanel from '@/components/ParcelPanel.vue'
import { RouterLink } from 'vue-router'
import {
  CLASSIFICATIONS,
  DEFAULT_MAP_VIEW,
  STATUS_COLORS,
  centroid,
  type ColorBy,
  type Parcel,
} from '@/data/reference'
import { useParcelStore } from '@/stores/parcels'
import { useToastStore } from '@/stores/toast'

const store = useParcelStore()
const toast = useToastStore()

// ---------------------------------------------------------------- panel state
type LayerKey = 'parcels' | 'brgy' | 'sections' | 'bldg' | 'biz'
const LAYERS: Array<{ key: LayerKey; name: string; swatch: string }> = [
  { key: 'parcels', name: 'Parcels', swatch: '#F6E7A6' },
  { key: 'brgy', name: 'Barangay boundary', swatch: '#B42318' },
  { key: 'sections', name: 'Tax map sections', swatch: '#1F5FAD' },
  { key: 'bldg', name: 'Buildings', swatch: '#8C6D46' },
  { key: 'biz', name: 'Businesses', swatch: '#7B3FA0' },
]
const visible = reactive<Record<LayerKey, boolean>>({ parcels: true, brgy: true, sections: true, bldg: false, biz: false })
const counts = computed<Partial<Record<LayerKey, number>>>(() => ({
  parcels: store.parcels.length,
  bldg: store.parcels.reduce((s, p) => s + p.buildings, 0),
  biz: store.parcels.filter((p) => p.cls === 'C').length,
}))

const COLOR_BY: Array<{ key: ColorBy; label: string }> = [
  { key: 'cls', label: 'Class' },
  { key: 'assess', label: 'Assessment' },
  { key: 'tax', label: 'Tax status' },
]

const TOOLS = [
  { key: 'select', label: '↖ Select' },
  { key: 'draw', label: '✎ Draw parcel', day: 31 },
  { key: 'edit', label: '◇ Edit vertices', day: 32 },
  { key: 'split', label: '✂ Split', day: 36 },
  { key: 'merge', label: '⊞ Merge', day: 37 },
  { key: 'measure', label: '📏 Measure', day: 35 },
] as const
function pickTool(t: (typeof TOOLS)[number]) {
  if ('day' in t) toast.show(`${t.label.slice(2)} arrives in Phase 2 (plan Day ${t.day}) with Leaflet-Geoman`)
}

const lowBandwidth = ref(false)

// The LGU's own classification codes and colours (LGU settings), else the built-in set.
const { lgu } = useLgu()
const classes = computed(() =>
  lgu.value?.config.classifications ??
  Object.entries(CLASSIFICATIONS).map(([code, v]) => ({ code, name: v.name, color: v.color })),
)
const coords = ref('14.6512° N, 121.1023° E')

const legend = computed(() => {
  if (store.colorBy === 'cls')
    return classes.value.map((c) => ({ color: c.color, label: `${c.name} (${c.code})` }))
  return Object.entries(STATUS_COLORS[store.colorBy]).map(([k, color]) => ({
    color,
    label: k === '—' ? 'No status (draft)' : k,
  }))
})
const legendTitle = computed(
  () => ({ cls: 'CLASSIFICATION', assess: 'ASSESSMENT STATUS', tax: 'TAX STATUS' })[store.colorBy],
)

// ---------------------------------------------------------------- map
const mapEl = ref<HTMLElement | null>(null)
let map: L.Map | undefined
const groups: Record<LayerKey | 'labels', L.LayerGroup> = {
  parcels: L.layerGroup(),
  labels: L.layerGroup(),
  brgy: L.layerGroup(),
  sections: L.layerGroup(),
  bldg: L.layerGroup(),
  biz: L.layerGroup(),
}
const polygons = new Map<number, L.Polygon>()

function fillOf(p: Parcel): string {
  if (store.colorBy === 'cls') return classes.value.find((c) => c.code === p.cls)?.color ?? '#DDDDDD'
  if (store.colorBy === 'assess') return STATUS_COLORS.assess[p.assess]
  return STATUS_COLORS.tax[p.tax]
}

function styleOf(p: Parcel): L.PathOptions {
  const selected = p.id === store.selectedId
  return {
    color: selected ? '#1F5FAD' : p.pin ? '#7A6A45' : '#8A5300',
    weight: selected ? 3 : p.pin ? 0.8 : 1.4,
    dashArray: p.pin ? undefined : '4 3',
    fillColor: fillOf(p),
    fillOpacity: selected ? 0.9 : 0.75,
  }
}

function restyle() {
  for (const p of store.parcels) polygons.get(p.id)?.setStyle(styleOf(p))
  if (store.selectedId) polygons.get(store.selectedId)?.bringToFront()
}

function drawParcels() {
  groups.parcels.clearLayers()
  groups.labels.clearLayers()
  groups.bldg.clearLayers()
  groups.biz.clearLayers()
  polygons.clear()
  for (const p of store.parcels) {
    const poly = L.polygon(p.ring, styleOf(p)).on('click', () => store.select(p.id))
    poly.on('mouseover', () => poly.setStyle({ weight: 2, color: '#1F5FAD' }))
    poly.on('mouseout', () => poly.setStyle(styleOf(p)))
    polygons.set(p.id, poly)
    groups.parcels.addLayer(poly)
    const c = centroid(p.ring)
    if (p.pin)
      groups.labels.addLayer(
        L.marker(c, { interactive: false, icon: L.divIcon({ className: 'plabel', html: p.pin.slice(-3), iconSize: [30, 12] }) }),
      )
    if (p.buildings)
      groups.bldg.addLayer(L.rectangle([[c[0] + 0.000005, c[1] - 0.00002], [c[0] + 0.00003, c[1] + 0.00002]], {
        color: '#8C6D46', weight: 0, fillOpacity: 0.75, interactive: false,
      }))
    if (p.cls === 'C')
      groups.biz.addLayer(L.circleMarker([c[0] - 0.000025, c[1] + 0.000025], {
        radius: 4, color: '#fff', weight: 1, fillColor: '#7B3FA0', fillOpacity: 1, interactive: false,
      }))
  }
  restyle()
}

function applyVisibility() {
  if (!map) return
  for (const key of Object.keys(visible) as LayerKey[]) {
    const show = visible[key]
    if (show && !map.hasLayer(groups[key])) groups[key].addTo(map)
    if (!show && map.hasLayer(groups[key])) map.removeLayer(groups[key])
  }
  const showLabels = visible.parcels && !lowBandwidth.value && map.getZoom() >= 18
  if (showLabels && !map.hasLayer(groups.labels)) groups.labels.addTo(map)
  if (!showLabels && map.hasLayer(groups.labels)) map.removeLayer(groups.labels)
}

onMounted(() => {
  map = L.map(mapEl.value!, { zoomControl: false, maxZoom: 21, zoomSnap: 0.25 })
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 21,
    maxNativeZoom: 19,
    attribution: '&copy; OpenStreetMap contributors',
  }).addTo(map)
  L.control.zoom({ position: 'topright' }).addTo(map)
  L.control.scale({ position: 'bottomright', imperial: false }).addTo(map)

  // Tax map sections (plan Day 39) will be drawn into groups.sections.
  drawParcels()
  if (store.parcels.length)
    map.fitBounds(L.latLngBounds(store.parcels.flatMap((p) => p.ring)), { padding: [16, 16] })
  else map.setView(DEFAULT_MAP_VIEW.center, DEFAULT_MAP_VIEW.zoom)
  drawBarangays()
  map.on('zoomend', applyVisibility)
  map.on('mousemove', (e: L.LeafletMouseEvent) => {
    coords.value = `${e.latlng.lat.toFixed(5)}° N, ${e.latlng.lng.toFixed(5)}° E`
  })
  applyVisibility()
  if (store.selected) map.panTo(centroid(store.selected.ring))
})

onBeforeUnmount(() => map?.remove())

// ---------------------------------------------------------------- barangay boundaries (plan Day 15)
const boundaries = useQuery({ queryKey: ['barangay-boundaries'], queryFn: fetchBarangayBoundaries, staleTime: 5 * 60_000 })
let fittedToBarangays = false

function drawBarangays() {
  const data = boundaries.data.value
  if (!map || !data) return
  groups.brgy.clearLayers()
  const layer = L.geoJSON(data, {
    interactive: false,
    style: { color: '#B42318', weight: 2, dashArray: '6 4', fill: false },
    // A label at each barangay's centre: a text node, never HTML, as names are edited by users.
    onEachFeature: (f: Feature<MultiPolygon, { name: string }>, l) => {
      const label = document.createElement('span')
      label.textContent = f.properties.name
      groups.brgy.addLayer(
        L.marker((l as L.Polygon).getBounds().getCenter(), {
          interactive: false,
          icon: L.divIcon({ className: 'brgy-label', html: label, iconSize: undefined }),
        }),
      )
    },
  })
  groups.brgy.addLayer(layer)
  // With no parcels yet, frame the LGU by its barangays instead of the default view.
  if (!store.parcels.length && !fittedToBarangays && data.features.length) {
    map.fitBounds(layer.getBounds(), { padding: [16, 16] })
    fittedToBarangays = true
  }
}
watch(() => boundaries.data.value, drawBarangays)

watch(() => store.colorBy, restyle)
watch(classes, restyle)
watch(() => store.selectedId, (id, old) => {
  restyle()
  if (old) {
    const prev = store.parcels.find((p) => p.id === old)
    if (prev) polygons.get(old)?.setStyle(styleOf(prev))
  }
})
watch([visible, lowBandwidth], applyVisibility, { deep: true })
watch(lowBandwidth, (on) => toast.show(on ? 'Low-bandwidth mode on · labels hidden' : 'Low-bandwidth mode off'))
</script>

<template>
  <div class="ws">
    <aside class="lp">
      <div class="row"><b class="head">Layers</b><span class="mute small right">No barangay loaded</span></div>
      <div class="layers">
        <label v-for="l in LAYERS" :key="l.key" class="lyr">
          <input v-model="visible[l.key]" type="checkbox" />
          <span class="sw" :style="{ background: l.swatch }" />{{ l.name }}
          <em>{{ counts[l.key] ?? '' }}</em>
        </label>
      </div>

      <div class="sec">COLOUR BY</div>
      <div class="seg">
        <button v-for="c in COLOR_BY" :key="c.key" :class="{ on: store.colorBy === c.key }" @click="store.colorBy = c.key">
          {{ c.label }}
        </button>
      </div>

      <div class="sec">DRAWING TOOLS</div>
      <div class="tools">
        <button v-for="t in TOOLS" :key="t.key" :class="{ on: t.key === 'select' }" @click="pickTool(t)">{{ t.label }}</button>
      </div>
      <label class="tg"><span>Snapping<small>Vertices · 2.0 m tolerance · Phase 2</small></span><input type="checkbox" checked disabled /></label>
      <label class="tg"><span>Overlap check on save<small>Warn before saving · Phase 2</small></span><input type="checkbox" checked disabled /></label>
      <label class="tg"><span>Low-bandwidth mode<small>Hide labels and imagery</small></span><input v-model="lowBandwidth" type="checkbox" /></label>
    </aside>

    <div class="mapw">
      <div ref="mapEl" class="map" aria-label="Tax map" />
      <div class="ov hint">Select mode · click a parcel to view its details</div>
      <div v-if="!store.parcels.length" class="ov nodata">
        <b>No parcels on the map yet</b>
        <span class="mute">Parcels appear here once your tax map is imported or drawn.</span>
        <RouterLink class="btn" to="/import">Go to Import Data</RouterLink>
      </div>
      <div class="ov bmap">
        <button class="on">Street</button>
        <button @click="toast.show('Satellite imagery is waiting on the government-use licence')">Satellite</button>
      </div>
      <div class="ov legend">
        <b class="sec">{{ legendTitle }}</b>
        <div v-for="i in legend" :key="i.label"><i :style="{ background: i.color }" />{{ i.label }}</div>
        <div><i class="draft" />Draft, no PIN</div>
      </div>
      <div class="ov coords"><span class="mono mute">{{ coords }} · EPSG:4326</span></div>
    </div>

    <ParcelPanel :parcel="store.selected" />
  </div>
</template>

<style>
.brgy-label { color: #B42318; font: 600 12px/1.2 inherit; text-transform: uppercase; letter-spacing: 0.5px; white-space: nowrap; text-shadow: 0 0 3px #fff, 0 0 3px #fff; transform: translate(-50%, -50%); }
</style>

<style scoped>
.ws { display: grid; grid-template-columns: 270px minmax(0, 1fr) 370px; height: calc(100vh - 150px); min-height: 620px; }
.lp { background: var(--card); overflow: auto; border-right: 1px solid var(--line); padding: 18px; display: grid; gap: 14px; align-content: start; }
.row { display: flex; align-items: center; gap: 8px; }
.head { color: var(--head); }
.right { margin-left: auto; }
.layers { display: grid; gap: 4px; }
.lyr { display: flex; align-items: center; gap: 10px; font-size: 13px; min-height: 28px; cursor: pointer; }
.lyr input { width: 16px; height: 16px; accent-color: var(--navy); }
.lyr .sw { width: 12px; height: 12px; border-radius: 2px; }
.lyr em { font-style: normal; margin-left: auto; color: var(--mute); font-size: 12px; }
.seg { display: flex; background: var(--soft); border-radius: 6px; padding: 3px; }
.seg button { flex: 1; border: 0; background: none; padding: 7px 4px; border-radius: 4px; font-size: 12px; font-weight: 600; color: var(--mute); cursor: pointer; min-height: 34px; }
.seg button.on { background: var(--card); color: var(--head); box-shadow: 0 1px 2px #0002; }
.tools { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.tools button { display: flex; align-items: center; gap: 8px; border: 1px solid var(--line); background: var(--card); border-radius: 6px; padding: 8px 10px; font-size: 13px; font-weight: 500; cursor: pointer; min-height: 40px; text-align: left; }
.tools button.on { border-color: var(--blue); background: var(--blueBg); color: var(--blue); font-weight: 600; }
.tg input:disabled { opacity: 0.5; cursor: not-allowed; }

.mapw { position: relative; background: var(--mapbg); overflow: hidden; }
.map { position: absolute; inset: 0; }
.ov { position: absolute; z-index: 500; background: var(--card); border: 1px solid var(--line); border-radius: 6px; font-size: 12px; box-shadow: 0 2px 6px #0001; }
.hint { top: 14px; left: 14px; padding: 6px 12px; font-weight: 500; }
.bmap { top: 14px; right: 60px; display: flex; padding: 3px; }
.bmap button { border: 0; background: none; padding: 5px 10px; border-radius: 4px; font-weight: 600; font-size: 12px; color: var(--mute); cursor: pointer; }
.bmap button.on { background: var(--navy); color: #fff; }
.legend { left: 14px; bottom: 14px; padding: 10px 14px 10px 12px; display: grid; gap: 5px; }
.legend div { display: flex; gap: 8px; align-items: center; }
.legend i { width: 14px; height: 10px; border: 1px solid #7a6a45; }
.legend i.draft { background: #fff; border: 1.5px dashed #8a5300; }
.coords { right: 120px; bottom: 14px; padding: 6px 10px; }
.nodata { top: 50%; left: 50%; transform: translate(-50%, -50%); padding: 18px 20px; display: grid; gap: 8px; justify-items: center; text-align: center; font-size: 13px; max-width: 320px; }

:deep(.plabel) { font: 500 9px var(--mono); color: #5a4a22; text-align: center; }

@media (max-width: 1100px) {
  .ws { grid-template-columns: 1fr; height: auto; }
  .mapw { height: 62vh; order: -1; }
  .lp { border: 0; border-top: 1px solid var(--line); }
}
</style>
