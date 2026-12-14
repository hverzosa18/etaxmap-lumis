/**
 * The Tax Map's drawing tools (plan Week 6), built on Leaflet-Geoman:
 * - draw a new parcel (Day 31) and edit a parcel's shape: move corners, add a corner by
 *   dragging an edge's midpoint, remove one by right-clicking it, move the whole shape, undo
 *   (Day 32);
 * - snap to the corners and edges of neighbouring parcels within an adjustable distance (Day 33);
 * - show where a shape overlaps other parcels, and earlier shapes (Days 32 and 34);
 * - measure distances and areas (Day 35).
 * The tools only change shapes on the map; the cards that use them save through the API.
 */
import L from 'leaflet'
import '@geoman-io/leaflet-geoman-free'
import '@geoman-io/leaflet-geoman-free/dist/leaflet-geoman.css'
import { computed, reactive, ref, shallowRef } from 'vue'
import type { MultiPolygon, Polygon, Position } from 'geojson'
import { formatArea, formatLength, lineLength, metresPerPixel, polygonArea } from '@/lib/geometry'
import type { Overlaps } from '@/lib/parcels'

export type Tool = 'select' | 'draw' | 'edit' | 'measure'
export type Shape = Polygon | MultiPolygon

export interface Measurement {
  kind: 'distance' | 'area'
  text: string
}

/** Layers the tools add are never snapped to or picked up by Geoman's own modes. */
const IGNORE = { pmIgnore: true, snapIgnore: true } as const
const BLUE = '#1F5FAD'
/** Width of the tool cards docked on the map's right (components/map/card.css). */
const CARD_WIDTH = 340

export function useMapTools() {
  let map: L.Map | undefined
  // An SVG renderer for the shape being worked on: Geoman drags SVG paths, and it keeps the
  // shape above the canvas of parcels.
  const svg = L.svg({ padding: 0.5 })
  const shapeStyle: L.PathOptions = { color: BLUE, weight: 2.5, fillColor: BLUE, fillOpacity: 0.18, renderer: svg }
  const groups = {
    work: L.layerGroup(),
    overlaps: L.layerGroup(),
    earlier: L.layerGroup(),
    measure: L.layerGroup(),
  }

  const tool = ref<Tool>('select')
  const snapping = reactive({ on: true, px: 15 })
  const view = reactive({ zoom: 18, lat: 14.6 })
  /** About how far the snapping distance reaches on the ground at the current zoom. */
  const snapMetres = computed(() => snapping.px * metresPerPixel(view.lat, view.zoom))

  /** The shape being drawn or edited, as GeoJSON; null until a drawing is finished. */
  const shape = shallowRef<Shape | null>(null)
  const history = shallowRef<Shape[]>([])
  const canUndo = computed(() => history.value.length > 1)
  const moving = ref(false)
  const measurements = ref<Measurement[]>([])
  const live = ref('')

  let layer: L.Polygon | null = null
  /** The parcel's own map shape, hidden from snapping while it is edited. */
  let original: L.Path | null = null
  let measuring: 'Line' | 'Polygon' | null = null
  let liveLatLngs: L.LatLng[] = []

  function pmOptions() {
    return {
      snappable: snapping.on,
      snapDistance: snapping.px,
      allowSelfIntersection: false,
      removeVertexOn: 'contextmenu' as const,
      pathOptions: shapeStyle,
      templineStyle: { color: BLUE, weight: 2 },
      hintlineStyle: { color: BLUE, weight: 1.5, dashArray: '5 5' },
    }
  }

  function attach(m: L.Map) {
    map = m
    for (const g of Object.values(groups)) g.addTo(m)
    m.pm.setGlobalOptions({ ...pmOptions(), layerGroup: groups.work })
    const track = () => {
      view.zoom = m.getZoom()
      view.lat = m.getCenter().lat
    }
    track()
    m.on('zoomend moveend', track)
    m.on('pm:create', onCreate)
    m.on('pm:drawstart', ({ workingLayer }: { workingLayer: L.Layer }) => {
      liveLatLngs = []
      workingLayer.on('pm:vertexadded', () => (liveLatLngs = flat((workingLayer as L.Polyline).getLatLngs())))
    })
    m.on('mousemove', (e: L.LeafletMouseEvent) => {
      if (measuring && liveLatLngs.length) live.value = describe(measuring, [...liveLatLngs, e.latlng])
    })
    document.addEventListener('keydown', onKey)
  }

  function detach() {
    document.removeEventListener('keydown', onKey)
  }

  function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape' && tool.value !== 'select') stop()
    if ((e.ctrlKey || e.metaKey) && e.key === 'z' && canUndo.value) {
      e.preventDefault()
      undo()
    }
  }

  /** Snapping settings changed: apply them to drawing and to the shape being edited. */
  function applySnapping() {
    if (!map) return
    map.pm.setGlobalOptions({ ...pmOptions(), layerGroup: measuring ? groups.measure : groups.work })
    if (layer && !moving.value) {
      layer.pm.disable()
      layer.pm.enable(pmOptions())
    }
  }

  // ------------------------------------------------------------ shape being drawn or edited
  const toShape = (l: L.Polygon) => l.toGeoJSON().geometry as Shape

  /** Puts a shape on the map, editable, replacing the one there. */
  function mount(geometry: Shape) {
    if (layer) groups.work.removeLayer(layer)
    const made = L.geoJSON(geometry, { style: () => shapeStyle, ...IGNORE }).getLayers()[0] as L.Polygon
    layer = L.polygon(made.getLatLngs() as L.LatLng[][], { ...shapeStyle, pmIgnore: false, snapIgnore: true })
    groups.work.addLayer(layer)
    watchLayer(layer)
    if (moving.value) layer.pm.enableLayerDrag()
    else layer.pm.enable(pmOptions())
    shape.value = geometry
  }

  function watchLayer(l: L.Polygon) {
    const changed = () => {
      shape.value = toShape(l)
      history.value = [...history.value, shape.value]
    }
    l.on('pm:edit', changed)
    l.on('pm:dragend', changed)
  }

  function onCreate(e: { layer: L.Layer; shape: string }) {
    if (measuring) return finishMeasure(e.layer as L.Polyline)
    if (tool.value !== 'draw') return
    groups.work.removeLayer(e.layer)
    const geometry = toShape(e.layer as L.Polygon)
    history.value = [geometry]
    mount(geometry)
  }

  // ------------------------------------------------------------ tools
  /** Back to selecting parcels: removes whatever the tools put on the map. */
  function stop() {
    map?.pm.disableDraw()
    if (layer) {
      layer.pm.disable()
      if (moving.value) layer.pm.disableLayerDrag()
    }
    layer = null
    moving.value = false
    for (const g of Object.values(groups)) g.clearLayers()
    if (original) (original.options as { snapIgnore?: boolean }).snapIgnore = false
    original = null
    measuring = null
    live.value = ''
    measurements.value = []
    shape.value = null
    history.value = []
    tool.value = 'select'
  }

  function startDraw() {
    stop()
    tool.value = 'draw'
    map?.pm.setGlobalOptions({ ...pmOptions(), layerGroup: groups.work })
    map?.pm.enableDraw('Polygon', pmOptions())
  }

  /** Edit a parcel's shape; its own map shape is left out of snapping meanwhile. */
  function startEdit(geometry: Shape, own?: L.Path | null) {
    stop()
    tool.value = 'edit'
    original = own ?? null
    if (original) (original.options as { snapIgnore?: boolean }).snapIgnore = true
    history.value = [geometry]
    mount(geometry)
    frame()
  }

  function undo() {
    if (!canUndo.value) return
    const previous = history.value.slice(0, -1)
    history.value = previous
    mount(previous.at(-1)!)
  }

  /** Switch between moving corners and moving the whole shape. */
  function toggleMove() {
    if (!layer) return
    if (moving.value) {
      layer.pm.disableLayerDrag()
      layer.pm.enable(pmOptions())
    } else {
      layer.pm.disable()
      layer.pm.enableLayerDrag()
    }
    moving.value = !moving.value
  }

  /** Zoom to the shape being worked on, in the part of the map the tool card leaves free. */
  function frame() {
    if (!map || !layer) return
    const wide = map.getSize().x > 700
    map.fitBounds(layer.getBounds(), {
      paddingTopLeft: [40, 70],
      paddingBottomRight: [wide ? CARD_WIDTH + 40 : 40, wide ? 40 : 320],
      maxZoom: 20,
    })
  }

  // ------------------------------------------------------------ overlaps and earlier shapes
  function showOverlaps(overlaps: Overlaps | null) {
    groups.overlaps.clearLayers()
    if (!overlaps?.features.length) return
    groups.overlaps.addLayer(
      L.geoJSON(overlaps, {
        ...IGNORE,
        interactive: false,
        style: { color: '#B42318', weight: 2, fillColor: '#F04438', fillOpacity: 0.6, renderer: svg },
      }),
    )
    layer?.bringToFront()
  }

  function showEarlier(shapes: Shape[]) {
    groups.earlier.clearLayers()
    for (const s of shapes)
      groups.earlier.addLayer(L.geoJSON(s, { ...IGNORE, interactive: false, style: { color: '#667085', weight: 1.5, dashArray: '4 4', fill: false, renderer: svg } }))
  }

  // ------------------------------------------------------------ measure
  function startMeasure(kind: 'Line' | 'Polygon') {
    // Switching between distance and area keeps what was measured so far.
    if (tool.value === 'measure') map?.pm.disableDraw()
    else stop()
    live.value = ''
    liveLatLngs = []
    tool.value = 'measure'
    measuring = kind
    map?.pm.setGlobalOptions({ ...pmOptions(), layerGroup: groups.measure })
    map?.pm.enableDraw(kind, { ...pmOptions(), pathOptions: { color: '#7A2E0E', weight: 2.5, fillOpacity: 0.12, dashArray: '6 4' }, allowSelfIntersection: true })
  }

  function finishMeasure(l: L.Polyline) {
    const kind = measuring!
    const text = describe(kind, flat(l.getLatLngs()))
    ;(l.options as { pmIgnore?: boolean; snapIgnore?: boolean }).snapIgnore = true
    l.bindTooltip(text, { permanent: true, direction: 'center', className: 'measure-tip' })
    measurements.value = [...measurements.value, { kind: kind === 'Line' ? 'distance' : 'area', text }]
    live.value = ''
    liveLatLngs = []
    map?.pm.enableDraw(kind, map.pm.getGlobalOptions() as object) // measure the next one straight away
  }

  function clearMeasurements() {
    groups.measure.clearLayers()
    measurements.value = []
    live.value = ''
  }

  return {
    tool, snapping, snapMetres, shape, canUndo, moving, measurements, live,
    attach, detach, applySnapping, startDraw, startEdit, startMeasure, stop, undo, toggleMove, frame,
    showOverlaps, showEarlier, clearMeasurements,
  }
}

export type MapTools = ReturnType<typeof useMapTools>

/** The corners of a line or polygon, in order, as one list. */
function flat(latlngs: L.LatLng[] | L.LatLng[][] | L.LatLng[][][]): L.LatLng[] {
  const first = latlngs[0]
  if (!first) return []
  if (Array.isArray(first)) return flat(first as L.LatLng[] | L.LatLng[][])
  return latlngs as L.LatLng[]
}

function describe(kind: 'Line' | 'Polygon', latlngs: L.LatLng[]): string {
  const pts: Position[] = latlngs.map((p) => [p.lng, p.lat])
  if (kind === 'Line') return formatLength(lineLength(pts))
  if (pts.length < 3) return formatLength(lineLength(pts))
  const ring = [...pts, pts[0]!]
  return `${formatArea(polygonArea({ type: 'Polygon', coordinates: [ring] }))} · perimeter ${formatLength(lineLength(ring))}`
}
