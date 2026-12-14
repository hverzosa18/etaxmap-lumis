/**
 * The Tax Map's drawing tools (plan Week 6), built on Leaflet-Geoman:
 * - draw a new parcel (Day 31) and edit a parcel's shape: move corners, add a corner by
 *   dragging an edge's midpoint, remove one by right-clicking it, move the whole shape, undo
 *   (Day 32);
 * - snap to the corners and edges of neighbouring parcels within an adjustable distance (Day 33);
 * - show where a shape overlaps other parcels, and earlier shapes (Days 32 and 34);
 * - measure distances and areas (Day 35);
 * - cut a parcel with lines (Day 36), preview a merge (Day 37) and draw a section's outline (Day 39).
 * The tools only change shapes on the map; the cards that use them save through the API.
 */
import L from 'leaflet'
import '@geoman-io/leaflet-geoman-free'
import '@geoman-io/leaflet-geoman-free/dist/leaflet-geoman.css'
import { computed, reactive, ref, shallowRef } from 'vue'
import type { LineString, MultiPolygon, Point, Polygon, Position } from 'geojson'
import { formatArea, formatLength, lineLength, metresPerPixel, polygonArea } from '@/lib/geometry'
import type { Overlaps } from '@/lib/parcels'

export type Tool = 'select' | 'draw' | 'edit' | 'measure' | 'split' | 'merge' | 'section' | 'boundary' | 'building'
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
    /** The parcel being split, or the parcels picked to merge. */
    target: L.layerGroup(),
    /** Split pieces or the merged shape, before saving. */
    preview: L.layerGroup(),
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
  /** Cutting lines drawn across the parcel being split. */
  const lines = shallowRef<LineString[]>([])
  let lineLayers: L.Polyline[] = []

  let layer: L.Polygon | null = null
  /** A building placed as a point (plan Day 58): a draggable marker. */
  const point = shallowRef<Point | null>(null)
  let marker: L.Marker | null = null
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
    if ((e.ctrlKey || e.metaKey) && e.key === 'z' && tool.value === 'split' && lines.value.length) {
      e.preventDefault()
      undoLine()
      return
    }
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
    if (tool.value === 'split') return addLine(e.layer as L.Polyline)
    if (tool.value === 'building' && e.shape === 'Marker') {
      groups.work.removeLayer(e.layer)
      map?.pm.disableDraw()
      const ll = (e.layer as L.Marker).getLatLng()
      return placePoint({ type: 'Point', coordinates: [ll.lng, ll.lat] })
    }
    if (tool.value !== 'draw' && tool.value !== 'section' && tool.value !== 'boundary' && tool.value !== 'building') return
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
    marker = null
    point.value = null
    moving.value = false
    for (const g of Object.values(groups)) g.clearLayers()
    if (original) (original.options as { snapIgnore?: boolean }).snapIgnore = false
    original = null
    measuring = null
    live.value = ''
    measurements.value = []
    lines.value = []
    lineLayers = []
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

  // ------------------------------------------------------------ split (Day 36)
  /** Cut a parcel: draw one or more lines across it; each line is snapped like any drawing. */
  function startSplit(geometry: Shape) {
    stop()
    tool.value = 'split'
    groups.target.addLayer(L.geoJSON(geometry, { ...IGNORE, interactive: false, style: { color: BLUE, weight: 3, fillOpacity: 0.08, renderer: svg } }))
    layer = null
    frameLayer(groups.target)
    drawLine()
  }

  function drawLine() {
    map?.pm.setGlobalOptions({ ...pmOptions(), layerGroup: groups.work })
    map?.pm.enableDraw('Line', { ...pmOptions(), pathOptions: { color: '#B42318', weight: 3, dashArray: '8 5', renderer: svg } })
  }

  function addLine(l: L.Polyline) {
    ;(l.options as { snapIgnore?: boolean }).snapIgnore = true
    lineLayers.push(l)
    lines.value = [...lines.value, l.toGeoJSON().geometry as LineString]
    drawLine() // the next cut straight away
  }

  function undoLine() {
    const last = lineLayers.pop()
    if (last) groups.work.removeLayer(last)
    lines.value = lines.value.slice(0, -1)
    showPreview([])
  }

  // ------------------------------------------------------------ merge (Day 37)
  function startMerge() {
    stop()
    tool.value = 'merge'
  }

  /** Outlines the parcels picked to merge. */
  function showTargets(shapes: Shape[]) {
    groups.target.clearLayers()
    for (const s of shapes) groups.target.addLayer(L.geoJSON(s, { ...IGNORE, interactive: false, style: { color: BLUE, weight: 3, fillColor: BLUE, fillOpacity: 0.25, renderer: svg } }))
  }

  /** Split pieces in alternating colours, or the merged shape. */
  const PIECE_COLORS = ['#1F5FAD', '#D97706', '#0E9384', '#9E3D9E', '#B42318', '#4E5BA6']
  function showPreview(shapes: Shape[]) {
    groups.preview.clearLayers()
    shapes.forEach((s, i) => {
      const c = PIECE_COLORS[i % PIECE_COLORS.length]!
      groups.preview.addLayer(L.geoJSON(s, { ...IGNORE, interactive: false, style: { color: c, weight: 2.5, fillColor: c, fillOpacity: 0.35, renderer: svg } }))
    })
  }

  // ------------------------------------------------------------ section outlines (Day 39)
  /** Draw a section's outline, or edit the one it has. */
  function startSection(geometry: Shape | null, kind: 'section' | 'boundary' | 'building' = 'section') {
    stop()
    tool.value = kind
    if (geometry) {
      history.value = [geometry]
      mount(geometry)
      frame()
    } else {
      map?.pm.setGlobalOptions({ ...pmOptions(), layerGroup: groups.work })
      map?.pm.enableDraw('Polygon', pmOptions())
    }
  }

  // ------------------------------------------------------------ buildings (Day 58)
  /** Draw or correct a building's footprint, or place it as a point. */
  function startBuilding(geometry: Shape | Point | null, kind: 'footprint' | 'point') {
    if (kind === 'footprint') return startSection(geometry && geometry.type !== 'Point' ? geometry : null, 'building')
    stop()
    tool.value = 'building'
    if (geometry?.type === 'Point') {
      placePoint(geometry)
      map?.setView([geometry.coordinates[1]!, geometry.coordinates[0]!], Math.max(map.getZoom(), 18))
    } else {
      map?.pm.setGlobalOptions({ ...pmOptions(), layerGroup: groups.work })
      map?.pm.enableDraw('Marker', { snappable: snapping.on, snapDistance: snapping.px, markerStyle: { icon: pointIcon() } } as object)
    }
  }

  const pointIcon = () => L.divIcon({ className: 'bldg-point', iconSize: [16, 16], html: '' })

  function placePoint(p: Point) {
    if (marker) groups.work.removeLayer(marker)
    marker = L.marker([p.coordinates[1]!, p.coordinates[0]!], { draggable: true, icon: pointIcon(), pmIgnore: true, snapIgnore: true } as L.MarkerOptions)
    marker.on('dragend', () => {
      const ll = marker!.getLatLng()
      point.value = { type: 'Point', coordinates: [ll.lng, ll.lat] }
    })
    groups.work.addLayer(marker)
    point.value = p
  }

  /** Draw or correct a barangay's outline: the same editing as a section's (drag, add, remove corners). */
  function startBoundary(geometry: Shape | null) {
    startSection(geometry, 'boundary')
  }

  /** Replace the shape being edited, as one more undoable step (e.g. an earlier outline brought back). */
  function load(geometry: Shape) {
    if (!layer) history.value = []
    history.value = [...history.value, geometry]
    map?.pm.disableDraw()
    mount(geometry)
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
    if (layer) frameLayer(layer)
  }

  function frameLayer(l: L.Polygon | L.LayerGroup) {
    if (!map) return
    const bounds = l instanceof L.LayerGroup ? L.featureGroup(l.getLayers()).getBounds() : l.getBounds()
    if (!bounds.isValid()) return
    const wide = map.getSize().x > 700
    map.fitBounds(bounds, {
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
    tool, snapping, snapMetres, shape, canUndo, moving, measurements, live, lines,
    attach, detach, applySnapping, startDraw, startEdit, startMeasure, stop, undo, toggleMove, frame,
    showOverlaps, showEarlier, clearMeasurements,
    startSplit, undoLine, startMerge, showTargets, showPreview, startSection, startBoundary, load, point, startBuilding,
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
