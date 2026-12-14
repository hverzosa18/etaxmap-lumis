<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import L from 'leaflet'
import type { Feature, MultiPolygon } from 'geojson'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { fetchBarangayBoundaries, fetchLguOutline } from '@/lib/api'
import { assessLabel, fetchParcel, fetchSection, fetchSectionMap, listParcels, taxLabel, type ApiParcel, type ApiSection, type ParcelMapProps } from '@/lib/parcels'
import { formatLength } from '@/lib/geometry'
import { useMapTools } from '@/composables/useMapTools'
import { useLgu } from '@/composables/useLgu'
import { useViewportParcels } from '@/composables/useViewportParcels'
import ParcelPanel from '@/components/ParcelPanel.vue'
import DrawParcelCard from '@/components/map/DrawParcelCard.vue'
import EditShapeCard from '@/components/map/EditShapeCard.vue'
import MeasureCard from '@/components/map/MeasureCard.vue'
import SplitCard from '@/components/map/SplitCard.vue'
import MergeCard from '@/components/map/MergeCard.vue'
import SectionCard from '@/components/map/SectionCard.vue'
import { CLASSIFICATIONS, DEFAULT_MAP_VIEW, NOT_CLASSIFIED, STATUS_COLORS, UNCLASSIFIED_COLOR, type ColorBy } from '@/data/reference'
import { useParcelStore } from '@/stores/parcels'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

const store = useParcelStore()
const session = useSessionStore()
const toast = useToastStore()
const queryClient = useQueryClient()
const viewport = useViewportParcels()
const features = computed(() => viewport.data.value?.features ?? [])

// ---------------------------------------------------------------- panel state
type LayerKey = 'parcels' | 'city' | 'brgy' | 'sections' | 'bldg' | 'biz'
const LAYERS: Array<{ key: LayerKey; name: string; swatch: string; later?: string }> = [
  { key: 'parcels', name: 'Parcels', swatch: '#F6E7A6' },
  { key: 'city', name: 'City boundary', swatch: '#1D2939' },
  { key: 'brgy', name: 'Barangay boundary', swatch: '#B42318' },
  { key: 'sections', name: 'Tax map sections', swatch: '#1F5FAD' },
  { key: 'bldg', name: 'Buildings', swatch: '#8C6D46', later: 'Phase 3' },
  { key: 'biz', name: 'Businesses', swatch: '#7B3FA0', later: 'Phase 3' },
]
const visible = reactive<Record<LayerKey, boolean>>({ parcels: true, city: true, brgy: true, sections: false, bldg: false, biz: false })
const parcelCount = computed(() => {
  if (viewport.tooFar.value) return ''
  const n = features.value.length
  return viewport.data.value?.truncated ? `${n.toLocaleString()}+` : n.toLocaleString()
})

const canSeeTax = computed(() => session.can('tax.view'))
const COLOR_BY = computed<Array<{ key: ColorBy; label: string }>>(() => [
  { key: 'cls', label: 'Class' },
  { key: 'assess', label: 'Assessment' },
  ...(canSeeTax.value ? [{ key: 'tax' as const, label: 'Tax status' }] : []),
])
if (store.colorBy === 'tax' && !canSeeTax.value) store.colorBy = 'cls'

// ---------------------------------------------------------------- drawing tools (plan Week 6)
const tools = useMapTools()
const canEditShapes = computed(() => session.can('parcels.geometry.edit'))
/** The parcel whose shape is being edited. */
const editing = ref<ApiParcel | null>(null)

const TOOLS = [
  { key: 'select', label: '↖ Select' },
  { key: 'draw', label: '✎ Draw parcel', shapes: true },
  { key: 'edit', label: '◇ Edit shape', shapes: true },
  { key: 'split', label: '✂ Split', shapes: true },
  { key: 'merge', label: '⊞ Merge', shapes: true },
  { key: 'measure', label: '📏 Measure' },
] as const

/** A parcel with its full shape and current version, fresh from the server. */
const loadParcel = (id: number) => queryClient.fetchQuery({ queryKey: ['parcel', id], queryFn: () => fetchParcel(id), staleTime: 0 })

async function pickTool(t: (typeof TOOLS)[number]) {
  if ('shapes' in t && !canEditShapes.value) return toast.show('Drawing, editing, splitting and merging shapes is for Tax Mappers and Assessors')
  if (t.key === 'select') return tools.stop()
  if (t.key === 'draw') return tools.startDraw()
  if (t.key === 'measure') return tools.startMeasure('Line')
  if (t.key === 'merge') {
    const first = store.selectedId
    tools.startMerge()
    picked.value = []
    if (first) await pick(first)
    return
  }
  // Edit shape and Split work on the selected parcel, with its full shape.
  const verb = t.key === 'edit' ? 'Edit shape' : 'Split'
  if (!store.selectedId) return toast.show(`Select a parcel on the map first, then choose ${verb}`)
  try {
    const parcel = await loadParcel(store.selectedId)
    if (!parcel.geometry) return toast.show(`${parcel.pin ?? 'This parcel'} has no shape yet. Use Draw parcel.`)
    editing.value = parcel
    if (t.key === 'edit') tools.startEdit(parcel.geometry, shapes.get(parcel.id))
    else tools.startSplit(parcel.geometry)
  } catch {
    toast.show('That parcel could not be loaded')
  }
}
watch(
  () => tools.tool.value,
  (t) => {
    if (t !== 'edit' && t !== 'split') editing.value = null
    if (t !== 'merge') picked.value = []
    if (t !== 'section') sectionEditing.value = null
    restyleAll()
  },
)

// ---------------------------------------------------------------- merge: parcels picked by clicking (plan Day 37)
const picked = ref<ApiParcel[]>([])
const picking = ref(false)
async function pick(id: number) {
  if (picked.value.some((p) => p.id === id)) {
    picked.value = picked.value.filter((p) => p.id !== id)
    return
  }
  picking.value = true
  try {
    const parcel = await loadParcel(id)
    if (tools.tool.value !== 'merge') return
    if (picked.value.length && parcel.barangay_id !== picked.value[0]!.barangay_id)
      return toast.show(`${parcel.pin ?? 'That parcel'} is in ${parcel.barangay?.name ?? 'another barangay'}. Only parcels in one barangay can be merged.`)
    picked.value = [...picked.value, parcel]
  } catch {
    toast.show('That parcel could not be loaded')
  } finally {
    picking.value = false
  }
}
function onSplit(children: ApiParcel[]) {
  tools.stop()
  viewport.refresh()
  store.select(children[0]?.id ?? null)
}
function onMerged(parcel: ApiParcel) {
  tools.stop()
  viewport.refresh()
  store.select(parcel.id)
}
watch(() => ({ ...tools.snapping }), tools.applySnapping)

function onDrawn(parcel: ApiParcel) {
  tools.stop()
  viewport.refresh()
  store.select(parcel.id)
}
function onShapeSaved(parcel: ApiParcel) {
  tools.stop()
  viewport.refresh()
  store.select(parcel.id)
}
function onDeleted() {
  tools.stop()
  store.select(null)
  viewport.refresh()
}

const HINTS: Record<string, string> = {
  draw: 'Draw mode · click to place corners, click the first corner to finish',
  edit: 'Edit mode · drag corners, or move the whole shape',
  measure: 'Measure mode · click to place points',
  split: 'Split mode · draw lines across the parcel',
  merge: 'Merge mode · click parcels to add or remove them',
  section: 'Section outline · draw or reshape it',
}
const overlapTolerance = computed(() => lgu.value?.config.mapping.overlap_tolerance_sqm ?? 1)

const lowBandwidth = ref(false)

// The LGU's own classification codes and colours (LGU settings), else the built-in set.
const { lgu } = useLgu()
const classes = computed(() =>
  lgu.value?.config.classifications ??
  Object.entries(CLASSIFICATIONS).map(([code, v]) => ({ code, name: v.name, color: v.color })),
)
const coords = ref('')

const legend = computed(() => {
  if (store.colorBy === 'cls')
    return [...classes.value.map((c) => ({ color: c.color, label: `${c.name} (${c.code})` })), { color: UNCLASSIFIED_COLOR, label: NOT_CLASSIFIED }]
  return Object.entries(STATUS_COLORS[store.colorBy]).map(([k, color]) => ({
    color,
    label: k === '—' ? 'No status' : k,
  }))
})
const legendTitle = computed(() => ({ cls: 'CLASSIFICATION', assess: 'ASSESSMENT STATUS', tax: 'TAX STATUS' })[store.colorBy])

// ---------------------------------------------------------------- base maps (plan Day 24)
type BaseMap = 'street' | 'none' | 'satellite'
const baseMap = ref<BaseMap>('street')
const street = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
  maxZoom: 21,
  maxNativeZoom: 19,
  attribution: '&copy; OpenStreetMap contributors',
})
function pickBaseMap(b: BaseMap) {
  if (b === 'satellite') return toast.show('Satellite imagery is waiting on the government-use licence')
  baseMap.value = b
}

// ---------------------------------------------------------------- map
const mapEl = ref<HTMLElement | null>(null)
let map: L.Map | undefined
const groups: Record<'parcels' | 'labels' | 'brgy' | 'city' | 'sections', L.LayerGroup> = {
  city: L.layerGroup(),
  sections: L.layerGroup(),
  parcels: L.layerGroup(),
  labels: L.layerGroup(),
  brgy: L.layerGroup(),
}
/** The drawn parcels by id, to restyle one without redrawing all. */
const shapes = new Map<number, L.Path>()
let hovered: number | null = null

function fillOf(p: ParcelMapProps): string {
  if (store.colorBy === 'cls') return classes.value.find((c) => c.code === p.classification)?.color ?? UNCLASSIFIED_COLOR
  if (store.colorBy === 'assess') return STATUS_COLORS.assess[assessLabel(p.assessment_status)]
  return STATUS_COLORS.tax[taxLabel(p.tax_status)]
}

function styleOf(p: ParcelMapProps): L.PathOptions {
  const selected = p.id === store.selectedId
  const hover = p.id === hovered
  return {
    color: selected || hover ? '#1F5FAD' : p.pin ? '#7A6A45' : '#8A5300',
    weight: selected ? 3 : hover ? 2 : p.pin ? 0.8 : 1.4,
    dashArray: p.pin ? undefined : '4 3',
    fillColor: fillOf(p),
    fillOpacity: selected ? 0.9 : 0.75,
  }
}

const propsOf = (id: number) => (shapes.get(id) as L.Path & { feature?: Feature<MultiPolygon, ParcelMapProps> })?.feature?.properties

function restyleOne(id: number | null) {
  if (id === null) return
  const props = propsOf(id)
  if (props) shapes.get(id)!.setStyle(styleOf(props))
}

function restyleAll() {
  for (const [id] of shapes) restyleOne(id)
  if (store.selectedId) (shapes.get(store.selectedId) as L.Polygon | undefined)?.bringToFront()
}

function drawParcels() {
  groups.parcels.clearLayers()
  shapes.clear()
  const data = viewport.data.value
  if (!data) return drawLabels()
  groups.parcels.addLayer(
    L.geoJSON<ParcelMapProps>(data, {
      style: (f) => styleOf(f!.properties),
      onEachFeature: (f: Feature<MultiPolygon, ParcelMapProps>, layer) => {
        const id = f.properties.id
        shapes.set(id, layer as L.Path)
        // While a drawing tool is on, clicks belong to the tool.
        layer.on('click', () => {
          if (tools.tool.value === 'select') store.select(id)
          else if (tools.tool.value === 'merge') pick(id)
        })
        layer.on('mouseover', () => {
          hovered = id
          restyleOne(id)
        })
        layer.on('mouseout', () => {
          if (hovered === id) hovered = null
          restyleOne(id)
        })
      },
    }),
  )
  restyleAll()
  drawLabels()
}

/** Last digits of the PIN on each parcel, when zoomed in close enough to read them. */
const LABEL_ZOOM = 19
const MAX_LABELS = 800
function drawLabels() {
  groups.labels.clearLayers()
  if (!map || lowBandwidth.value || !visible.parcels || map.getZoom() < LABEL_ZOOM) return
  const view = map.getBounds()
  let n = 0
  for (const [id, layer] of shapes) {
    const props = propsOf(id)
    const bounds = (layer as L.Polygon).getBounds()
    if (!props?.pin || !view.intersects(bounds)) continue
    if (++n > MAX_LABELS) break
    const label = document.createElement('span')
    label.textContent = props.pin.slice(-3)
    groups.labels.addLayer(
      L.marker(bounds.getCenter(), { interactive: false, pmIgnore: true, snapIgnore: true, icon: L.divIcon({ className: 'plabel', html: label, iconSize: [30, 12] }) }),
    )
  }
}

function applyVisibility() {
  if (!map) return
  const want = { parcels: visible.parcels && !viewport.tooFar.value, brgy: visible.brgy, city: visible.city, labels: visible.parcels, sections: visible.sections }
  for (const key of Object.keys(want) as Array<keyof typeof want>) {
    if (want[key] && !map.hasLayer(groups[key])) groups[key].addTo(map)
    if (!want[key] && map.hasLayer(groups[key])) map.removeLayer(groups[key])
  }
  const showStreet = baseMap.value === 'street'
  if (showStreet && !map.hasLayer(street)) street.addTo(map).bringToBack()
  if (!showStreet && map.hasLayer(street)) map.removeLayer(street)
}

// The view is kept for the session, so coming back to the map returns to the same place.
const VIEW_KEY = 'taxmap.view'
function savedView(): { center: [number, number]; zoom: number } | null {
  try {
    return JSON.parse(sessionStorage.getItem(VIEW_KEY) ?? 'null')
  } catch {
    return null
  }
}

onMounted(() => {
  // Canvas draws thousands of parcels far faster than one SVG element each.
  map = L.map(mapEl.value!, { zoomControl: false, maxZoom: 21, zoomSnap: 0.25, preferCanvas: true })
  L.control.zoom({ position: 'topright' }).addTo(map)
  L.control.scale({ position: 'bottomright', imperial: false }).addTo(map)

  const saved = savedView()
  if (saved) map.setView(saved.center, saved.zoom)
  else map.setView(DEFAULT_MAP_VIEW.center, DEFAULT_MAP_VIEW.zoom)
  applyVisibility()
  drawBarangays()
  drawCity()

  map.on('moveend', () => {
    const c = map!.getCenter()
    sessionStorage.setItem(VIEW_KEY, JSON.stringify({ center: [c.lat, c.lng], zoom: map!.getZoom() }))
    drawLabels()
  })
  map.on('zoomend', applyVisibility)
  map.on('zoomend', drawSections) // section labels only when zoomed in
  map.on('mousemove', (e: L.LeafletMouseEvent) => {
    coords.value = `${e.latlng.lat.toFixed(5)}° N, ${e.latlng.lng.toFixed(5)}° E`
  })
  viewport.attach(map)
  tools.attach(map)
  if (store.focusId) zoomTo(store.focusId)
  openSectionFromRoute()
})

onBeforeUnmount(() => {
  tools.stop()
  tools.detach()
  map?.remove()
})

// ---------------------------------------------------------------- zoom to a parcel (search, parcel list)
async function zoomTo(id: number) {
  try {
    const parcel = await queryClient.fetchQuery({ queryKey: ['parcel', id], queryFn: () => fetchParcel(id) })
    if (!map) return
    if (!parcel.geometry) return toast.show(`${parcel.pin ?? 'This parcel'} has no shape on the map yet`)
    map.fitBounds(L.geoJSON(parcel.geometry).getBounds(), { padding: [40, 40], maxZoom: 19 })
  } catch {
    toast.show('That parcel could not be loaded')
  } finally {
    store.focusId = null
  }
}
watch(
  () => store.focusId,
  (id) => id && map && zoomTo(id),
)

// ---------------------------------------------------------------- barangay boundaries (plan Day 15)
const boundaries = useQuery({ queryKey: ['barangay-boundaries'], queryFn: fetchBarangayBoundaries, staleTime: 5 * 60_000 })

function drawBarangays() {
  const data = boundaries.data.value
  if (!map || !data) return
  groups.brgy.clearLayers()
  // Boundaries and their labels are not parcels: drawing tools never snap to them.
  const layer = L.geoJSON(data, {
    interactive: false,
    pmIgnore: true,
    snapIgnore: true,
    style: { color: '#B42318', weight: 2, dashArray: '6 4', fill: false },
    // A label at each barangay's centre: a text node, never HTML, as names are edited by users.
    onEachFeature: (f: Feature<MultiPolygon, { name: string }>, l) => {
      const label = document.createElement('span')
      label.textContent = f.properties.name
      groups.brgy.addLayer(
        L.marker((l as L.Polygon).getBounds().getCenter(), {
          interactive: false,
          pmIgnore: true,
          snapIgnore: true,
          icon: L.divIcon({ className: 'brgy-label', html: label, iconSize: undefined }),
        }),
      )
    },
  })
  groups.brgy.addLayer(layer)
  // On a first visit, frame the LGU by its barangays instead of the default view.
  if (!savedView() && !store.focusId && data.features.length) map.fitBounds(layer.getBounds(), { padding: [16, 16] })
}
watch(() => boundaries.data.value, drawBarangays)

// ---------------------------------------------------------------- the city's outline
const outline = useQuery({ queryKey: ['lgu-outline'], queryFn: fetchLguOutline, staleTime: 5 * 60_000 })
/** Shown under the layer list while any barangay outline is traced from parcels. */
const provisionalOutlines = computed(() => !!outline.data.value?.properties.provisional)

function drawCity() {
  const data = outline.data.value
  if (!map || !data?.geometry) return
  groups.city.clearLayers()
  // A wide pale halo under a dark line keeps the edge readable on streets and satellite alike.
  for (const style of [
    { color: '#FFFFFF', weight: 7, opacity: 0.7 },
    { color: '#1D2939', weight: 3, opacity: 1 },
  ])
    groups.city.addLayer(L.geoJSON(data as Feature<MultiPolygon>, { interactive: false, pmIgnore: true, snapIgnore: true, style: { ...style, fill: false } }))
}
watch(() => outline.data.value, drawCity)

// ---------------------------------------------------------------- tax map sections (plan Day 39)
const sectionMap = useQuery({ queryKey: ['sections', 'map'], queryFn: fetchSectionMap, staleTime: 5 * 60_000, enabled: computed(() => visible.sections) })
const SECTION_LABEL_ZOOM = 16

function drawSections() {
  groups.sections.clearLayers()
  const data = sectionMap.data.value
  if (!map || !data) return
  const labels = map.getZoom() >= SECTION_LABEL_ZOOM
  groups.sections.addLayer(
    L.geoJSON(data, {
      interactive: false,
      pmIgnore: true,
      snapIgnore: true,
      // Traced outlines are provisional: drawn fainter until someone redraws them.
      style: (f) => ({ color: '#1F5FAD', weight: f?.properties.provisional ? 1.5 : 2.2, dashArray: f?.properties.provisional ? '2 5' : '8 4', fill: false }),
      onEachFeature: (f, l) => {
        if (!labels || f.properties.id === sectionEditing.value?.id) return
        const label = document.createElement('span')
        label.textContent = `S${String(f.properties.number).padStart(2, '0')}`
        groups.sections.addLayer(
          L.marker((l as L.Polygon).getBounds().getCenter(), { interactive: false, pmIgnore: true, snapIgnore: true, icon: L.divIcon({ className: 'section-label', html: label, iconSize: undefined }) }),
        )
      },
    }),
  )
}
watch(() => sectionMap.data.value, drawSections)

/** PIN Assignment's Sections tab opens a section here: /tax-map?section=ID. */
const route = useRoute()
const router = useRouter()
const sectionEditing = ref<ApiSection | null>(null)
async function openSectionFromRoute() {
  const id = Number(route.query.section)
  if (!id || !map) return
  visible.sections = true
  try {
    const section = await fetchSection(id)
    if (section.geometry) map.fitBounds(L.geoJSON(section.geometry).getBounds(), { padding: [40, 40] })
    if (!canEditShapes.value) return
    tools.startSection(section.geometry ?? null)
    sectionEditing.value = section
    drawSections()
  } catch {
    toast.show('That section could not be loaded')
  }
}
watch(() => route.query.section, openSectionFromRoute)
function closeSection() {
  tools.stop()
  if (route.query.section) router.replace({ query: { ...route.query, section: undefined } })
}
function onSectionSaved() {
  closeSection()
  sectionMap.refetch()
}

// Whether the LGU has any parcels at all, for the empty state.
const anyParcels = useQuery({
  queryKey: ['parcels', 'any'],
  queryFn: async () => (await listParcels({}, null, 1)).data.length > 0,
  staleTime: 60_000,
})

watch(() => viewport.data.value, drawParcels)
watch(() => store.colorBy, restyleAll)
watch(classes, restyleAll)
watch(
  () => store.selectedId,
  (id, old) => {
    restyleOne(old)
    restyleOne(id)
    if (id) (shapes.get(id) as L.Polygon | undefined)?.bringToFront()
  },
)
watch([visible, lowBandwidth, baseMap, viewport.tooFar], () => {
  applyVisibility()
  drawLabels()
})
watch(lowBandwidth, (on) => {
  if (on) baseMap.value = 'none'
  toast.show(on ? 'Low-bandwidth mode on · labels and base map hidden' : 'Low-bandwidth mode off')
})

function onSaved() {
  viewport.refresh()
}
</script>

<template>
  <div class="ws">
    <aside class="lp">
      <div class="row">
        <b class="head">Layers</b>
        <span class="mute small right" aria-live="polite">{{ viewport.loading.value ? 'Loading…' : '' }}</span>
      </div>
      <div class="layers">
        <label v-for="l in LAYERS" :key="l.key" class="lyr" :class="{ later: l.later }">
          <input v-model="visible[l.key]" type="checkbox" :disabled="!!l.later" />
          <span class="sw" :style="{ background: l.swatch }" />{{ l.name }}
          <em>{{ l.later ?? (l.key === 'parcels' ? parcelCount : '') }}</em>
        </label>
      </div>
      <p v-if="provisionalOutlines" class="mute small note">Boundaries are traced from parcels (provisional) until the official file is uploaded.</p>

      <div class="sec">COLOUR BY</div>
      <div class="seg">
        <button v-for="c in COLOR_BY" :key="c.key" :class="{ on: store.colorBy === c.key }" :aria-pressed="store.colorBy === c.key" @click="store.colorBy = c.key">
          {{ c.label }}
        </button>
      </div>

      <div class="sec">DRAWING TOOLS</div>
      <div class="tools">
        <button
          v-for="t in TOOLS"
          :key="t.key"
          :class="{ on: t.key === tools.tool.value, later: 'shapes' in t && !canEditShapes }"
          :aria-pressed="t.key === tools.tool.value"
          @click="pickTool(t)"
        >
          {{ t.label }}
        </button>
      </div>
      <label class="tg">
        <span>Snapping<small>To neighbouring corners and edges · within {{ tools.snapping.px }} px, about {{ formatLength(tools.snapMetres.value) }} at this zoom</small></span>
        <input v-model="tools.snapping.on" type="checkbox" />
      </label>
      <input
        v-model.number="tools.snapping.px"
        class="range"
        type="range"
        min="4"
        max="40"
        step="1"
        :disabled="!tools.snapping.on"
        aria-label="Snapping distance in screen pixels"
      />
      <div class="tg"><span>Overlap check on save<small>Overlaps over {{ overlapTolerance }} m² are shown in red and need Save anyway</small></span></div>
      <label class="tg"><span>Low-bandwidth mode<small>Hide labels and the base map</small></span><input v-model="lowBandwidth" type="checkbox" /></label>
    </aside>

    <div class="mapw">
      <div ref="mapEl" class="map" aria-label="Tax map" />
      <div class="ov hint" role="status">
        <template v-if="viewport.error.value">{{ viewport.error.value }}</template>
        <template v-else-if="viewport.tooFar.value && visible.parcels">Zoom in to see parcels</template>
        <template v-else-if="viewport.data.value?.truncated">Showing the first {{ parcelCount.slice(0, -1) }} parcels · zoom in to see all</template>
        <template v-else-if="HINTS[tools.tool.value]">{{ HINTS[tools.tool.value] }}</template>
        <template v-else>Select mode · click a parcel to view its details</template>
      </div>
      <DrawParcelCard v-if="tools.tool.value === 'draw'" :tools="tools" @saved="onDrawn" />
      <EditShapeCard v-if="tools.tool.value === 'edit' && editing" :key="editing.id" :tools="tools" :parcel="editing" @saved="onShapeSaved" @deleted="onDeleted" />
      <MeasureCard v-if="tools.tool.value === 'measure'" :tools="tools" />
      <SplitCard v-if="tools.tool.value === 'split' && editing" :key="editing.id" :tools="tools" :parcel="editing" @saved="onSplit" />
      <MergeCard v-if="tools.tool.value === 'merge'" :tools="tools" :picked="picked" :loading="picking" @remove="pick" @saved="onMerged" />
      <SectionCard v-if="tools.tool.value === 'section' && sectionEditing" :key="sectionEditing.id" :tools="tools" :section="sectionEditing" @saved="onSectionSaved" @close="closeSection" />
      <div v-if="anyParcels.data.value === false" class="ov nodata">
        <b>No parcels on the map yet</b>
        <span class="mute">Parcels appear here once your tax map is imported or drawn.</span>
        <RouterLink class="btn" to="/import">Go to Import Data</RouterLink>
      </div>
      <div class="ov bmap" role="group" aria-label="Base map">
        <button :class="{ on: baseMap === 'street' }" :aria-pressed="baseMap === 'street'" @click="pickBaseMap('street')">Street</button>
        <button :class="{ on: baseMap === 'none' }" :aria-pressed="baseMap === 'none'" @click="pickBaseMap('none')">None</button>
        <button @click="pickBaseMap('satellite')">Satellite</button>
      </div>
      <div class="ov legend">
        <b class="sec">{{ legendTitle }}</b>
        <div v-for="i in legend" :key="i.label"><i :style="{ background: i.color }" />{{ i.label }}</div>
        <div><i class="draft" />Draft, no PIN</div>
      </div>
      <div class="ov coords"><span class="mono mute">{{ coords }} · EPSG:4326</span></div>
    </div>

    <ParcelPanel :parcel-id="store.selectedId" @saved="onSaved" />
  </div>
</template>

<style>
.measure-tip { font: 600 12px/1.2 inherit; background: #fff; border: 1px solid #7A2E0E; color: #7A2E0E; box-shadow: none; }
.section-label { color: #1F5FAD; font: 700 11px/1.2 var(--mono); white-space: nowrap; text-shadow: 0 0 3px #fff, 0 0 3px #fff; transform: translate(-50%, -50%); }
.brgy-label { color: #B42318; font: 600 12px/1.2 inherit; text-transform: uppercase; letter-spacing: 0.5px; white-space: nowrap; text-shadow: 0 0 3px #fff, 0 0 3px #fff; transform: translate(-50%, -50%); }
</style>

<style scoped>
.ws { display: grid; grid-template-columns: 270px minmax(0, 1fr) 370px; height: calc(100vh - 150px); min-height: 620px; }
.lp { background: var(--card); overflow: auto; border-right: 1px solid var(--line); padding: 18px; display: grid; gap: 14px; align-content: start; }
.row { display: flex; align-items: center; gap: 8px; }
.head { color: var(--head); }
.right { margin-left: auto; }
.layers { display: grid; gap: 4px; }
.note { margin: 6px 0 0; line-height: 1.35; }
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
.tools button.later { color: var(--mute); }
.range { width: 100%; accent-color: var(--navy); margin-top: -6px; }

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
.lyr.later { color: var(--mute); cursor: default; }
.lyr input:disabled { opacity: 0.4; }

@media (max-width: 1100px) {
  .ws { grid-template-columns: 1fr; height: auto; }
  .mapw { height: 62vh; order: -1; }
  .lp { border: 0; border-top: 1px solid var(--line); }
}
</style>
