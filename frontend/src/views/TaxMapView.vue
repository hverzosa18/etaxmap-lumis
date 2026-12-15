<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import L from 'leaflet'
import type { Feature, MultiPolygon } from 'geojson'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { fetchBarangayBoundaries, fetchBarangayOutline, fetchLguOutline, type BarangayOutline } from '@/lib/api'
import { assessLabel, fetchParcel, fetchSection, fetchSectionMap, listParcels, taxLabel, type ApiParcel, type ApiSection, type ParcelMapProps } from '@/lib/parcels'
import { formatLength } from '@/lib/geometry'
import { fetchMapSources, listScans } from '@/lib/scans'
import { loadVectorGrid, MIN_TILE_ZOOM, type TileParcel } from '@/lib/vectorgrid'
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
import BarangayOutlineCard from '@/components/map/BarangayOutlineCard.vue'
import BuildingShapeCard from '@/components/map/BuildingShapeCard.vue'
import { useBuildingLayer } from '@/composables/useBuildingLayer'
import { usePhotoLayer } from '@/composables/usePhotoLayer'
import { useBusinessLayer } from '@/composables/useBusinessLayer'
import { useBuildingStore } from '@/stores/buildings'
import PrintDialog from '@/components/map/PrintDialog.vue'
import { CLASSIFICATIONS, DEFAULT_MAP_COLORS, DEFAULT_MAP_VIEW, NOT_CLASSIFIED, UNCLASSIFIED_COLOR, type ColorBy } from '@/data/reference'
import { useParcelStore } from '@/stores/parcels'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

const store = useParcelStore()
const session = useSessionStore()
const toast = useToastStore()
const queryClient = useQueryClient()
// In low-bandwidth mode the map asks for simpler shapes (plan Day 50).
const viewport = useViewportParcels(250, () => lowBandwidth.value)
const features = computed(() => viewport.data.value?.features ?? [])

// ---------------------------------------------------------------- panel state
type LayerKey = 'parcels' | 'city' | 'brgy' | 'sections' | 'roads' | 'bldg' | 'photos' | 'biz'
const LAYERS: Array<{ key: LayerKey; name: string; swatch: string; later?: string }> = [
  { key: 'parcels', name: 'Parcels', swatch: '#F6E7A6' },
  { key: 'city', name: 'City boundary', swatch: '#1D2939' },
  { key: 'brgy', name: 'Barangay boundary', swatch: '#B42318' },
  { key: 'sections', name: 'Tax map sections', swatch: '#1F5FAD' },
  { key: 'bldg', name: 'Buildings', swatch: '#8C6D46' },
  { key: 'photos', name: 'Photos', swatch: '#1F5FAD' },
  { key: 'biz', name: 'Businesses', swatch: '#7B3FA0' },
]
const visible = reactive<Record<LayerKey, boolean>>({ parcels: true, city: true, brgy: true, sections: false, roads: false, bldg: false, photos: false, biz: false })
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
    if (t !== 'boundary') outlineEditing.value = null
    if (t !== 'building' && buildingStore.shapeEdit) {
      buildingStore.shapeEdit = null
      buildingLayer.redraw()
    }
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
  refreshMap()
  store.select(children[0]?.id ?? null)
}
function onMerged(parcel: ApiParcel) {
  tools.stop()
  refreshMap()
  store.select(parcel.id)
}
watch(() => ({ ...tools.snapping }), tools.applySnapping)

function onDrawn(parcel: ApiParcel) {
  tools.stop()
  refreshMap()
  store.select(parcel.id)
}
function onShapeSaved(parcel: ApiParcel) {
  tools.stop()
  refreshMap()
  store.select(parcel.id)
}
function onDeleted() {
  tools.stop()
  store.select(null)
  refreshMap()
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

// Low-bandwidth mode (plan Day 50) is remembered on this device: it is about the connection.
const LOW_BANDWIDTH_KEY = 'taxmap.lowBandwidth'
const lowBandwidth = ref(localStorage.getItem(LOW_BANDWIDTH_KEY) === '1')

// The LGU's own classification codes and colours (LGU settings), else the built-in set.
const { lgu } = useLgu()
const classes = computed(() =>
  lgu.value?.config.classifications ??
  Object.entries(CLASSIFICATIONS).map(([code, v]) => ({ code, name: v.name, color: v.color })),
)
const coords = ref('')

// Status colours: the LGU's own (LGU Settings → Map colours), else the defaults (plan Day 47).
const mapColors = computed(() => lgu.value?.config.map_colors ?? DEFAULT_MAP_COLORS)
type ThemeKey = string
/** The legend entry a parcel falls in, for the current colouring. */
function themeOf(p: ParcelMapProps): ThemeKey {
  if (store.colorBy === 'cls') return p.classification ?? ''
  if (store.colorBy === 'assess') return p.assessment_status ?? 'draft'
  return p.tax_status ?? 'none'
}
/** How many parcels in view fall in each legend entry. */
const themeCounts = computed(() => {
  const counts = new Map<ThemeKey, number>()
  for (const f of features.value) counts.set(themeOf(f.properties), (counts.get(themeOf(f.properties)) ?? 0) + 1)
  return counts
})
const legend = computed(() => {
  const entries: Array<{ key: ThemeKey; color: string; label: string }> =
    store.colorBy === 'cls'
      ? [...classes.value.map((c) => ({ key: c.code, color: c.color, label: `${c.name} (${c.code})` })), { key: '', color: UNCLASSIFIED_COLOR, label: NOT_CLASSIFIED }]
      : store.colorBy === 'assess'
        ? (['assessed', 'for_appraisal', 'unassessed', 'draft'] as const).map((k) => ({ key: k, color: mapColors.value.assessment[k], label: assessLabel(k) }))
        : (['paid', 'unpaid', 'delinquent', 'none'] as const).map((k) => ({ key: k, color: mapColors.value.tax[k], label: k === 'none' ? 'No status' : taxLabel(k) }))
  const showCounts = !viewport.tooFar.value && features.value.length > 0
  return entries.map((e) => ({ ...e, count: showCounts ? (themeCounts.value.get(e.key) ?? 0) : null }))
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
  if (b === 'satellite' && !sources.data.value?.satellite)
    return toast.show('Satellite imagery is not set up yet: it needs a provider whose licence allows government use')
  if (b !== 'none' && lowBandwidth.value) lowBandwidth.value = false
  baseMap.value = b
}

// ---------------------------------------------------------------- vector tiles (plan Day 49)
/**
 * Zoomed out, or with more parcels in view than GeoJSON can carry, the parcels come as vector
 * tiles: built and cached by the server, drawn by Leaflet.VectorGrid. Clicking one selects it;
 * drawing tools and PIN labels need the closer GeoJSON view.
 */
const zoom = ref(0)
let parcelTiles: (L.GridLayer & { redraw(): unknown }) | undefined
const showTiles = computed(
  () => visible.parcels && zoom.value >= MIN_TILE_ZOOM && (viewport.tooFar.value || !!viewport.data.value?.truncated),
)
function tileStyle(p: TileParcel): L.PathOptions {
  return {
    fill: true,
    fillColor: fillOf(p as unknown as ParcelMapProps),
    fillOpacity: 0.75,
    color: p.has_pin ? '#7A6A45' : '#8A5300',
    weight: zoom.value >= 15 ? 0.6 : 0.3,
  }
}
async function applyTiles() {
  if (!map) return
  if (showTiles.value && !parcelTiles) {
    const Lv = await loadVectorGrid()
    if (!map || parcelTiles) return
    parcelTiles = Lv.vectorGrid.protobuf('/api/tiles/parcels/{z}/{x}/{y}.mvt', {
      pane: 'parcelTiles',
      rendererFactory: Lv.canvas.tile,
      interactive: true,
      minZoom: MIN_TILE_ZOOM,
      maxZoom: 21,
      fetchOptions: { credentials: 'same-origin', headers: { Accept: 'application/vnd.mapbox-vector-tile' } },
      vectorTileLayerStyles: { parcels: (p: TileParcel) => tileStyle(p) },
      getFeatureId: (f: { properties: TileParcel }) => f.properties.id,
    } as unknown as L.VectorGrid.ProtobufOptions) as unknown as L.GridLayer & { redraw(): unknown }
    // Tiles exist only at whole zooms. Leaflet's GridLayer.redraw() takes the map's zoom as is,
    // so with zoomSnap 0.25 a redraw at 14.25 asked for /14.25/x/y.mvt (404): round it here.
    const grid = parcelTiles as unknown as { _clampZoom(z: number): number }
    const clampZoom = grid._clampZoom.bind(grid)
    grid._clampZoom = (z) => clampZoom(Math.round(z))
    parcelTiles.on('click', (e: L.LeafletEvent & { layer?: { properties?: TileParcel } }) => {
      const id = e.layer?.properties?.id
      if (id && tools.tool.value === 'select') store.select(id)
    })
  }
  if (!parcelTiles) return
  if (showTiles.value && !map.hasLayer(parcelTiles)) parcelTiles.addTo(map)
  if (!showTiles.value && map.hasLayer(parcelTiles)) map.removeLayer(parcelTiles)
}
/** After a parcel changes: reload the GeoJSON view and redraw the tiles (the server's tile version moved on). */
function refreshMap() {
  viewport.refresh()
  parcelTiles?.redraw()
}
watch(showTiles, applyTiles)

// ---------------------------------------------------------------- outside layers and scans (plan Day 48)
/** Satellite and roads tiles, when the server is set up with a licensed provider (config/map.php). */
const sources = useQuery({ queryKey: ['map-sources'], queryFn: fetchMapSources, staleTime: Infinity })
let satellite: L.TileLayer | undefined
let roads: L.TileLayer | undefined
function outsideLayer(kind: 'satellite' | 'roads'): L.TileLayer | undefined {
  const src = sources.data.value?.[kind]
  if (!src) return undefined
  if (kind === 'satellite')
    return (satellite ??= L.tileLayer(src.url, { maxZoom: 21, maxNativeZoom: src.max_zoom, attribution: src.attribution }))
  return (roads ??= L.tileLayer(src.url, { pane: 'roads', maxZoom: 21, maxNativeZoom: src.max_zoom, attribution: src.attribution }))
}

/** Georeferenced cadastral scans, drawn under the parcels with their own opacity. */
const scansQuery = useQuery({ queryKey: ['scans'], queryFn: listScans, staleTime: 60_000 })
const readyScans = computed(() => (scansQuery.data.value ?? []).filter((s) => s.status === 'ready' && s.tile_url && s.bounds))
const scanOn = reactive<Record<number, boolean>>({})
const scanOpacity = reactive<Record<number, number>>({})
const scanLayers = new Map<number, L.TileLayer>()
function applyScans() {
  if (!map) return
  for (const s of readyScans.value) {
    scanOpacity[s.id] ??= 0.7
    let layer = scanLayers.get(s.id)
    if (!layer) {
      const [w, south, e, n] = s.bounds!
      layer = L.tileLayer(s.tile_url!, {
        pane: 'scans',
        bounds: L.latLngBounds([south, w], [n, e]),
        minZoom: Math.max(0, s.min_zoom! - 3),
        minNativeZoom: s.min_zoom!,
        maxNativeZoom: s.max_zoom!,
        maxZoom: 21,
      })
      scanLayers.set(s.id, layer)
    }
    const want = !!scanOn[s.id] && !lowBandwidth.value
    if (want && !map.hasLayer(layer)) layer.addTo(map)
    if (!want && map.hasLayer(layer)) map.removeLayer(layer)
    layer.setOpacity(scanOpacity[s.id]!)
  }
  for (const [id, layer] of scanLayers)
    if (!readyScans.value.some((s) => s.id === id)) {
      map.removeLayer(layer)
      scanLayers.delete(id)
    }
}

// ---------------------------------------------------------------- map
const mapEl = ref<HTMLElement | null>(null)
let map: L.Map | undefined

// ---------------------------------------------------------------- print (plan Day 51)
const printOpen = ref(false)
function viewBbox(): [number, number, number, number] | null {
  if (!map) return null
  const b = map.getBounds()
  return [b.getWest(), b.getSouth(), b.getEast(), b.getNorth()]
}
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
  if (store.colorBy === 'assess') return mapColors.value.assessment[p.assessment_status ?? 'draft'] ?? UNCLASSIFIED_COLOR
  return mapColors.value.tax[p.tax_status ?? 'none'] ?? UNCLASSIFIED_COLOR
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
  const want = { parcels: visible.parcels && !viewport.tooFar.value && !viewport.data.value?.truncated, brgy: visible.brgy, city: visible.city, labels: visible.parcels, sections: visible.sections }
  for (const key of Object.keys(want) as Array<keyof typeof want>) {
    if (want[key] && !map.hasLayer(groups[key])) groups[key].addTo(map)
    if (!want[key] && map.hasLayer(groups[key])) map.removeLayer(groups[key])
  }
  const showStreet = baseMap.value === 'street'
  if (showStreet && !map.hasLayer(street)) street.addTo(map).bringToBack()
  if (!showStreet && map.hasLayer(street)) map.removeLayer(street)
  const sat = outsideLayer('satellite')
  if (sat && baseMap.value === 'satellite' && !map.hasLayer(sat)) sat.addTo(map).bringToBack()
  if (sat && baseMap.value !== 'satellite' && map.hasLayer(sat)) map.removeLayer(sat)
  const road = outsideLayer('roads')
  const showRoads = visible.roads && !lowBandwidth.value
  if (road && showRoads && !map.hasLayer(road)) road.addTo(map)
  if (road && !showRoads && map.hasLayer(road)) map.removeLayer(road)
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
  // Scans lie between the base map (200) and the parcels (400); roads and their names on top.
  map.createPane('scans').style.zIndex = '250'
  map.createPane('parcelTiles').style.zIndex = '390'
  const roadPane = map.createPane('roads')
  roadPane.style.zIndex = '450'
  roadPane.style.pointerEvents = 'none'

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
  zoom.value = map.getZoom()
  map.on('zoomend', () => (zoom.value = map!.getZoom()))
  map.on('zoomend', applyVisibility)
  map.on('zoomend', drawSections) // section labels only when zoomed in
  map.on('mousemove', (e: L.LeafletMouseEvent) => {
    coords.value = `${e.latlng.lat.toFixed(5)}° N, ${e.latlng.lng.toFixed(5)}° E`
  })
  viewport.attach(map)
  tools.attach(map)
  buildingLayer.attach(map)
  photoLayer.attach(map)
  businessLayer.attach(map)
  if (store.focusId) zoomTo(store.focusId)
  openSectionFromRoute()
  openOutlineFromRoute()
  applyScans()
  openScanFromRoute() // the scan list may already be loaded, so the watcher would not fire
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
    // The barangay whose outline is being edited is left out: its red line would cover the blue
    // outline being edited, and stay at the old position until saved.
    filter: (f) => f.properties?.id !== outlineEditing.value?.id,
    // A label at each barangay's centre: a text node, never HTML, as names are edited by users.
    onEachFeature: (f: Feature<MultiPolygon, { id: number; name: string }>, l) => {
      // While a barangay's outline is edited, its neighbours' outlines can be snapped to.
      if (outlineEditing.value && f.properties.id !== outlineEditing.value.id) (l.options as { snapIgnore?: boolean }).snapIgnore = false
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

/** Barangay Settings opens a barangay's outline for editing here: /tax-map?outline=ID (System Admins). */
const outlineEditing = ref<BarangayOutline | null>(null)
const canEditOutlines = computed(() => session.can('barangays.manage'))
async function openOutlineFromRoute() {
  const id = Number(route.query.outline)
  if (!id || !map) return
  if (!canEditOutlines.value) {
    toast.show('Barangay outlines are changed by System Admins')
    return router.replace({ query: { ...route.query, outline: undefined } })
  }
  visible.brgy = true
  try {
    const outline = await fetchBarangayOutline(id)
    if (outline.geometry) map.fitBounds(L.geoJSON(outline.geometry).getBounds(), { padding: [40, 40] })
    tools.startBoundary(outline.geometry ?? null)
    outlineEditing.value = outline
  } catch {
    toast.show('That barangay could not be loaded')
  }
}
watch(() => route.query.outline, openOutlineFromRoute)
watch(outlineEditing, drawBarangays)
/** Shapes whose edges the Simplify corners button keeps corners on, so shared edges stay matched. */
const parcelNeighbours = computed(() => features.value.filter((f) => f.properties.id !== editing.value?.id && f.geometry).map((f) => f.geometry))
const barangayShapes = (except?: number) => (boundaries.data.value?.features ?? []).filter((f) => f.properties.id !== except).map((f) => f.geometry)
const outlineNeighbours = computed(() => barangayShapes(outlineEditing.value?.id))
const sectionNeighbours = computed(() => [
  ...(sectionMap.data.value?.features ?? []).filter((f) => f.properties.id !== sectionEditing.value?.id).map((f) => f.geometry),
  ...barangayShapes(),
])
function closeOutline() {
  tools.stop()
  if (route.query.outline) router.replace({ query: { ...route.query, outline: undefined } })
}

// ---------------------------------------------------------------- buildings (plan Days 56-58)
const buildingStore = useBuildingStore()
const buildingLayer = useBuildingLayer({
  isOn: () => visible.bldg,
  hiddenId: () => buildingStore.shapeEdit?.building.id ?? null,
  clickable: () => tools.tool.value === 'select',
  onPick: (buildingId, parcelId) => {
    buildingStore.open(parcelId, buildingId)
    store.select(parcelId)
  },
})
watch(() => visible.bldg, () => buildingLayer.update())
const buildingCount = computed(() => {
  if (!visible.bldg) return ''
  if (buildingLayer.zoomedOut.value) return 'Zoom in'
  const n = buildingLayer.count.value
  return buildingLayer.truncated.value ? `${n.toLocaleString()}+` : n.toLocaleString()
})
/** The Buildings tab asks to draw a footprint or place a point. */
watch(
  () => buildingStore.shapeEdit,
  (edit) => {
    if (!edit || !map) return
    visible.bldg = true
    const g = edit.building.geometry
    tools.startBuilding(g, edit.kind)
    buildingLayer.redraw()
    // Nothing drawn yet: show the parcel it goes on.
    if (!g || (edit.kind === 'point') !== (g.type === 'Point')) zoomTo(edit.building.parcel_id)
  },
)
function closeBuilding() {
  tools.stop()
}

// ---------------------------------------------------------------- businesses (plan Day 67)
const businessLayer = useBusinessLayer({
  isOn: () => visible.biz,
  clickable: () => tools.tool.value === 'select',
  onPick: (b) => {
    if (b.parcel_id === null) return toast.show(`${b.name} is not on a parcel yet: link it from a parcel's Businesses tab`)
    buildingStore.open(b.parcel_id, b.id, 'Businesses')
    store.select(b.parcel_id)
  },
})
watch(() => visible.biz, () => businessLayer.update())
const businessCount = computed(() => {
  if (!visible.biz) return ''
  if (businessLayer.zoomedOut.value) return 'Zoom in'
  const n = businessLayer.count.value
  return businessLayer.truncated.value ? `${n.toLocaleString()}+` : n.toLocaleString()
})

// ---------------------------------------------------------------- photos (plan Day 60)
const photoLayer = usePhotoLayer({
  isOn: () => visible.photos,
  clickable: () => tools.tool.value === 'select',
  onPick: (p) => {
    if (p.of === 'building') buildingStore.open(p.parcel_id!, p.of_id)
    store.select(p.parcel_id)
  },
})
watch(() => visible.photos, () => photoLayer.update())
const photoCount = computed(() => (!visible.photos ? '' : photoLayer.zoomedOut.value ? 'Zoom in' : photoLayer.count.value.toLocaleString()))
/** "Show where taken" in a gallery: fly there and mark the spot for a few seconds. */
let photoSpot: L.Marker | null = null
watch(
  () => buildingStore.photoAt,
  (at) => {
    if (!at || !map) return
    buildingStore.photoAt = null
    visible.photos = true
    map.setView([at.lat, at.lng], Math.max(map.getZoom(), 19))
    photoSpot?.remove()
    photoSpot = L.marker([at.lat, at.lng], { icon: L.divIcon({ className: 'photo-pin spot', iconSize: [26, 26], html: '' }), interactive: false }).addTo(map)
    const spot = photoSpot
    setTimeout(() => spot.remove(), 6000)
  },
)

// Whether the LGU has any parcels at all, for the empty state.
const anyParcels = useQuery({
  queryKey: ['parcels', 'any'],
  queryFn: async () => (await listParcels({}, null, 1)).data.length > 0,
  staleTime: 60_000,
})

watch(() => viewport.data.value, drawParcels)
watch(() => store.colorBy, () => {
  restyleAll()
  parcelTiles?.redraw()
})
watch([classes, mapColors], () => {
  restyleAll()
  parcelTiles?.redraw()
})
watch(
  () => store.selectedId,
  (id, old) => {
    restyleOne(old)
    restyleOne(id)
    if (id) (shapes.get(id) as L.Polygon | undefined)?.bringToFront()
  },
)
watch([visible, lowBandwidth, baseMap, viewport.tooFar, () => sources.data.value], () => {
  applyVisibility()
  drawLabels()
  applyScans()
})
watch([readyScans, scanOn, scanOpacity], applyScans, { deep: true })

/** Import Data's "View on map" opens a scan here: /tax-map?scan=ID. */
function openScanFromRoute() {
  const id = Number(route.query.scan)
  const scan = readyScans.value.find((s) => s.id === id)
  if (!id || !scan || !map) return
  scanOn[id] = true
  const [w, south, e, n] = scan.bounds!
  map.fitBounds(L.latLngBounds([south, w], [n, e]), { padding: [30, 30] })
  router.replace({ query: { ...route.query, scan: undefined } })
}
watch([readyScans, () => route.query.scan], openScanFromRoute)
watch(lowBandwidth, (on) => {
  localStorage.setItem(LOW_BANDWIDTH_KEY, on ? '1' : '0')
  if (on) baseMap.value = 'none'
  else if (baseMap.value === 'none') baseMap.value = 'street'
  refreshMap()
  toast.show(on ? 'Low-bandwidth mode on · simpler shapes; labels, base map, scans and roads hidden' : 'Low-bandwidth mode off')
})

function onSaved() {
  refreshMap()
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
          <em>{{ l.later ?? (l.key === 'parcels' ? parcelCount : l.key === 'bldg' ? buildingCount : l.key === 'photos' ? photoCount : l.key === 'biz' ? businessCount : '') }}</em>
        </label>
      </div>
      <label class="lyr" :class="{ later: !sources.data.value?.roads }">
        <input v-model="visible.roads" type="checkbox" :disabled="!sources.data.value?.roads" />
        <span class="sw" style="background: #667085" />Roads and names
        <em>{{ sources.data.value?.roads ? '' : 'Not set up' }}</em>
      </label>
      <p v-if="provisionalOutlines" class="mute small note">Boundaries are traced from parcels (provisional) until the official file is uploaded.</p>

      <template v-if="readyScans.length">
        <div class="sec">SCANNED MAPS</div>
        <div class="scans">
          <div v-for="s in readyScans" :key="s.id" class="scan">
            <label class="lyr"><input v-model="scanOn[s.id]" type="checkbox" />{{ s.name }}</label>
            <input
              v-if="scanOn[s.id]"
              v-model.number="scanOpacity[s.id]"
              class="range"
              type="range"
              min="0.1"
              max="1"
              step="0.05"
              :aria-label="`Opacity of ${s.name}`"
            />
          </div>
        </div>
      </template>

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
      <label class="tg"><span>Low-bandwidth mode<small>Simpler shapes; no labels, base map, scans or roads. Remembered on this device.</small></span><input v-model="lowBandwidth" type="checkbox" /></label>
    </aside>

    <div class="mapw">
      <div ref="mapEl" class="map" aria-label="Tax map" />
      <div class="ov hint" role="status">
        <template v-if="viewport.error.value">{{ viewport.error.value }}</template>
        <template v-else-if="viewport.tooFar.value && visible.parcels && zoom < MIN_TILE_ZOOM">Zoom in to see parcels</template>
        <template v-else-if="showTiles">Overview · click a parcel to view it, zoom in further to draw or edit</template>
        <template v-else-if="HINTS[tools.tool.value]">{{ HINTS[tools.tool.value] }}</template>
        <template v-else>Select mode · click a parcel to view its details</template>
      </div>
      <DrawParcelCard v-if="tools.tool.value === 'draw'" :tools="tools" @saved="onDrawn" />
      <EditShapeCard v-if="tools.tool.value === 'edit' && editing" :key="editing.id" :tools="tools" :parcel="editing" :neighbours="parcelNeighbours" @saved="onShapeSaved" @deleted="onDeleted" />
      <MeasureCard v-if="tools.tool.value === 'measure'" :tools="tools" />
      <SplitCard v-if="tools.tool.value === 'split' && editing" :key="editing.id" :tools="tools" :parcel="editing" @saved="onSplit" />
      <MergeCard v-if="tools.tool.value === 'merge'" :tools="tools" :picked="picked" :loading="picking" @remove="pick" @saved="onMerged" />
      <SectionCard v-if="tools.tool.value === 'section' && sectionEditing" :key="sectionEditing.id" :tools="tools" :section="sectionEditing" :neighbours="sectionNeighbours" @saved="onSectionSaved" @close="closeSection" />
      <BuildingShapeCard
        v-if="tools.tool.value === 'building' && buildingStore.shapeEdit"
        :key="`${buildingStore.shapeEdit.building.id}-${buildingStore.shapeEdit.kind}`"
        :tools="tools"
        :building="buildingStore.shapeEdit.building"
        :kind="buildingStore.shapeEdit.kind"
        @saved="closeBuilding"
        @close="closeBuilding"
      />
      <BarangayOutlineCard v-if="tools.tool.value === 'boundary' && outlineEditing" :key="outlineEditing.id" :tools="tools" :outline="outlineEditing" :neighbours="outlineNeighbours" @saved="closeOutline" @close="closeOutline" />
      <div v-if="anyParcels.data.value === false" class="ov nodata">
        <b>No parcels on the map yet</b>
        <span class="mute">Parcels appear here once your tax map is imported or drawn.</span>
        <RouterLink class="btn" to="/import">Go to Import Data</RouterLink>
      </div>
      <div class="ov bmap" role="group" aria-label="Base map">
        <button :class="{ on: baseMap === 'street' }" :aria-pressed="baseMap === 'street'" @click="pickBaseMap('street')">Street</button>
        <button :class="{ on: baseMap === 'none' }" :aria-pressed="baseMap === 'none'" @click="pickBaseMap('none')">None</button>
        <button :class="{ on: baseMap === 'satellite', later: !sources.data.value?.satellite }" :aria-pressed="baseMap === 'satellite'" @click="pickBaseMap('satellite')">Satellite</button>
      </div>
      <button class="ov prn" @click="printOpen = true">Print</button>
      <div class="ov legend">
        <b class="sec">{{ legendTitle }}</b>
        <div v-for="i in legend" :key="i.label"><i :style="{ background: i.color }" />{{ i.label }}<span v-if="i.count !== null" class="n">{{ i.count.toLocaleString() }}</span></div>
        <div><i class="draft" />Draft, no PIN</div>
      </div>
      <div class="ov coords"><span class="mono mute">{{ coords }} · EPSG:4326</span></div>
    </div>

    <ParcelPanel :parcel-id="store.selectedId" @saved="onSaved" />
    <PrintDialog v-model:open="printOpen" :bbox="viewBbox" :color-by="store.colorBy" :color-label="legendTitle" />
  </div>
</template>

<style>
.photo-pin { background: #1F5FAD; border: 2px solid #fff; border-radius: 50%; box-shadow: 0 1px 3px rgb(16 24 40 / 40%); }
.photo-pin.spot { background: transparent; border: 3px solid #1F5FAD; box-shadow: 0 0 0 4px rgb(31 95 173 / 25%); }
.photo-tip { padding: 4px; }
.photo-tip img { display: block; border-radius: 4px; }
.photo-tip span { display: block; max-width: 160px; white-space: normal; padding-top: 4px; font-size: 12px; }
.bldg-point { background: #8C6D46; border: 2px solid #fff; border-radius: 50%; box-shadow: 0 0 0 2px #1F5FAD; cursor: move; }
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
.scans { display: grid; gap: 4px; }
.scan .range { margin-top: 0; }
.bmap button.later { opacity: 0.55; }

.mapw { position: relative; background: var(--mapbg); overflow: hidden; }
.map { position: absolute; inset: 0; }
.ov { position: absolute; z-index: 500; background: var(--card); border: 1px solid var(--line); border-radius: 6px; font-size: 12px; box-shadow: 0 2px 6px #0001; }
.hint { top: 14px; left: 14px; padding: 6px 12px; font-weight: 500; }
.bmap { top: 14px; right: 60px; display: flex; padding: 3px; }
.prn { top: 56px; right: 60px; border: 0; padding: 7px 14px; font-weight: 600; font-size: 12px; color: var(--head); cursor: pointer; }
.prn:hover { color: var(--blue); }
.bmap button { border: 0; background: none; padding: 5px 10px; border-radius: 4px; font-weight: 600; font-size: 12px; color: var(--mute); cursor: pointer; }
.bmap button.on { background: var(--navy); color: #fff; }
.legend { left: 14px; bottom: 14px; padding: 10px 14px 10px 12px; display: grid; gap: 5px; }
.legend div { display: flex; gap: 8px; align-items: center; }
.legend i { width: 14px; height: 10px; border: 1px solid #7a6a45; }
.legend .n { margin-left: auto; padding-left: 12px; color: var(--mute); font-variant-numeric: tabular-nums; }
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
