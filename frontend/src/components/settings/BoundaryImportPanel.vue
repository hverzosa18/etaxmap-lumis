<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import L from 'leaflet'
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import StatusBadge from '@/components/StatusBadge.vue'
import { useBarangays } from '@/composables/useBarangays'
import {
  errorMessages,
  fetchBoundaryImport,
  saveBoundaryImport,
  SOURCE_SRS,
  updateBoundaryMatches,
  uploadBoundaryFile,
  type BoundaryFeature,
} from '@/lib/api'
import { useToastStore } from '@/stores/toast'

/*
 * Plan Day 14: upload a zipped Shapefile or GeoJSON, wait for the server to read it, check
 * the suggested barangay for each shape on a map, correct them, and save.
 */
const emit = defineEmits<{ close: [] }>()
const toast = useToastStore()
const queryClient = useQueryClient()
const { barangays } = useBarangays()

const file = ref<File | null>(null)
const sourceSrs = ref('')
const importId = ref<number | null>(null)
const errors = ref<string[]>([])

const upload = useMutation({
  mutationFn: () => uploadBoundaryFile(file.value!, sourceSrs.value || null),
  onSuccess: (data) => {
    importId.value = data.id
    errors.value = []
  },
  onError: (e) => (errors.value = errorMessages(e)),
})

const imp = useQuery({
  queryKey: computed(() => ['boundary-import', importId.value]),
  queryFn: () => fetchBoundaryImport(importId.value!),
  enabled: computed(() => importId.value !== null),
  // Ask again every 2 seconds while the server is still reading the file.
  refetchInterval: (q) => (['uploaded', 'processing'].includes(q.state.data?.status ?? 'uploaded') ? 2000 : false),
})
const data = computed(() => imp.data.value)
const working = computed(() => upload.isPending.value || (importId.value !== null && ['uploaded', 'processing'].includes(data.value?.status ?? 'uploaded')))

// Matches as edited on screen: feature id → barangay id.
const matches = ref<Record<number, number | null>>({})
watch(data, (d) => {
  if (d?.status === 'ready' || d?.status === 'saved') {
    matches.value = Object.fromEntries(d.features.map((f) => [f.id, f.barangay_id]))
  }
})
const changed = computed(() => (data.value?.features ?? []).filter((f) => (matches.value[f.id] ?? null) !== f.barangay_id))
const taken = computed(() => new Set(Object.values(matches.value).filter((v): v is number => v !== null)))
const matchedCount = computed(() => taken.value.size)
const nameOf = (id: number | null) => barangays.value.find((b) => b.id === id)?.name
const replacing = computed(() => [...taken.value].filter((id) => barangays.value.find((b) => b.id === id)?.hasBoundary).length)

const save = useMutation({
  mutationFn: async () => {
    if (changed.value.length) {
      await updateBoundaryMatches(importId.value!, changed.value.map((f) => ({ feature_id: f.id, barangay_id: matches.value[f.id] ?? null })))
    }
    return saveBoundaryImport(importId.value!)
  },
  onSuccess: (res) => {
    toast.show(`Saved ${res.saved_count} barangay boundar${res.saved_count === 1 ? 'y' : 'ies'}`)
    queryClient.invalidateQueries({ queryKey: ['barangays'] })
    queryClient.invalidateQueries({ queryKey: ['barangay-boundaries'] })
    emit('close')
  },
  onError: (e) => (errors.value = errorMessages(e)),
})

function onSave() {
  const msg = replacing.value
    ? `Save ${matchedCount.value} boundaries? ${replacing.value} barangay(s) already have a boundary, which will be replaced.`
    : `Save ${matchedCount.value} boundaries?`
  if (window.confirm(msg)) save.mutate()
}

function restart() {
  importId.value = null
  file.value = null
  errors.value = []
}

// --- Map preview ---
const mapEl = ref<HTMLDivElement>()
let map: L.Map | null = null
const layers = new Map<number, L.GeoJSON>()
const selected = ref<number | null>(null)

const style = (f: BoundaryFeature): L.PathOptions => {
  const on = selected.value === f.id
  const matched = (matches.value[f.id] ?? null) !== null
  return { color: on ? '#1D4ED8' : matched ? '#067647' : '#B42318', weight: on ? 3 : 1.5, fillOpacity: on ? 0.35 : 0.15 }
}

function drawMap() {
  const d = data.value
  if (!d || !mapEl.value) return
  if (!map) {
    map = L.map(mapEl.value, { zoomSnap: 0.25 })
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '&copy; OpenStreetMap contributors',
    }).addTo(map)
  }
  layers.forEach((l) => l.remove())
  layers.clear()
  for (const f of d.features) {
    const layer = L.geoJSON(f.geometry, { style: () => style(f) })
      .bindTooltip(() => `${f.label ?? 'Shape #' + f.id} → ${nameOf(matches.value[f.id] ?? null) ?? 'not matched'}`, { sticky: true })
      .on('click', () => select(f.id, false))
      .addTo(map)
    layers.set(f.id, layer)
  }
  const all = L.featureGroup([...layers.values()])
  if (all.getLayers().length) map.fitBounds(all.getBounds(), { padding: [12, 12] })
}

function select(id: number, zoom = true) {
  selected.value = id
  const layer = layers.get(id)
  if (zoom && layer && map) map.fitBounds(layer.getBounds(), { padding: [40, 40], maxZoom: 17 })
  document.getElementById(`bf-${id}`)?.scrollIntoView({ block: 'nearest' })
}

watch(
  () => data.value?.status,
  async (s) => {
    if (s === 'ready') {
      await nextTick()
      drawMap()
    }
  },
)
watch([matches, selected], () => {
  for (const f of data.value?.features ?? []) layers.get(f.id)?.setStyle(style(f))
}, { deep: true })
onBeforeUnmount(() => map?.remove())

const METHOD: Record<string, string> = { code: 'Matched by PSGC code', name: 'Matched by name', manual: 'Chosen by you' }
</script>

<template>
  <div class="bip">
    <div class="chead">
      <div>
        <h2>Upload barangay boundaries</h2>
        <div class="mute small">Zipped Shapefile (.shp, .shx, .dbf and .prj) or GeoJSON, up to 50 MB</div>
      </div>
      <button class="btn" @click="emit('close')">Close</button>
    </div>

    <div v-if="errors.length" class="errs" role="alert"><b>Not saved:</b><ul><li v-for="e in errors" :key="e">{{ e }}</li></ul></div>

    <!-- Step 1: choose the file -->
    <div v-if="importId === null || data?.status === 'failed'" class="form">
      <div v-if="data?.status === 'failed'" class="f wide fail" role="alert">
        <b>{{ data.original_name }} could not be read.</b> {{ data.error }}
      </div>
      <label class="f wide">Boundary file
        <input type="file" accept=".zip,.geojson,.json" @change="(e) => { file = (e.target as HTMLInputElement).files?.[0] ?? null; importId = null }" />
      </label>
      <label class="f wide">Coordinate system
        <select v-model="sourceSrs">
          <option value="">Read it from the file (.prj)</option>
          <option v-for="s in SOURCE_SRS" :key="s.code" :value="s.code">{{ s.name }} · {{ s.code }}</option>
        </select>
        <span class="mute small">Only needed when the Shapefile has no .prj. Ask your GIS provider if unsure.</span>
      </label>
      <div class="f wide"><button class="btn p" :disabled="!file || upload.isPending.value" @click="upload.mutate()">{{ upload.isPending.value ? 'Uploading…' : 'Upload and read file' }}</button></div>
    </div>

    <!-- Step 2: wait -->
    <div v-else-if="working" class="empty" aria-live="polite">Reading {{ data?.original_name ?? 'the file' }}… this can take a minute for large files.</div>

    <!-- Step 3: review matches -->
    <template v-else-if="data?.status === 'ready'">
      <div class="summary">
        <b>{{ data.feature_count }}</b> shapes found · <b>{{ matchedCount }}</b> matched to a barangay
        <span v-if="data.skipped_count"> · {{ data.skipped_count }} non-polygon feature(s) ignored</span>
        <span v-if="replacing"> · <b>{{ replacing }}</b> will replace an existing boundary</span>
      </div>
      <div class="review">
        <div ref="mapEl" class="pmap" role="img" aria-label="Map preview of the uploaded shapes. Green shapes are matched, red are not." />
        <div class="scroll list">
          <table>
            <thead><tr><th>Shape in file</th><th>Barangay</th></tr></thead>
            <tbody>
              <tr v-for="f in data.features" :id="`bf-${f.id}`" :key="f.id" :class="{ sel: selected === f.id }" @click="select(f.id)">
                <td>
                  <b>{{ f.label ?? `Shape #${f.id}` }}</b>
                  <div class="mute small">{{ f.area_hectares.toLocaleString() }} ha<span v-if="f.match_method && matches[f.id] === f.barangay_id"> · {{ METHOD[f.match_method] }}</span></div>
                </td>
                <td @click.stop>
                  <select v-model="matches[f.id]" :aria-label="`Barangay for ${f.label ?? 'shape ' + f.id}`" @focus="select(f.id)">
                    <option :value="null">Not a barangay / skip</option>
                    <option v-for="b in barangays" :key="b.id" :value="b.id" :disabled="taken.has(b.id) && matches[f.id] !== b.id">
                      {{ b.name }}{{ taken.has(b.id) && matches[f.id] !== b.id ? ' (used)' : '' }}
                    </option>
                  </select>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
      <div class="iact">
        <button class="btn" @click="restart">Upload a different file</button>
        <button class="btn p" :disabled="!matchedCount || save.isPending.value" @click="onSave">{{ save.isPending.value ? 'Saving…' : `Save ${matchedCount} boundaries` }}</button>
      </div>
    </template>

    <div v-else-if="data?.status === 'saved'" class="empty"><StatusBadge tone="ok">Saved</StatusBadge> This upload has been saved.</div>
  </div>
</template>

<style scoped>
.bip { border-bottom: 1px solid var(--line); margin-bottom: 8px; }
.wide { grid-column: 1 / -1; }
.fail { padding: 10px 12px; border-radius: 6px; background: var(--redBg); color: var(--red); }
.errs { margin: 0 20px 12px; padding: 10px 12px; border-radius: 6px; background: var(--redBg); color: var(--red); font-size: 13px; }
.errs ul { margin: 4px 0 0; padding-left: 18px; }
.summary { padding: 0 20px 12px; font-size: 13px; }
.review { display: grid; grid-template-columns: minmax(0, 3fr) minmax(280px, 2fr); gap: 12px; padding: 0 20px 12px; }
.pmap { height: 440px; border: 1px solid var(--line); border-radius: 6px; }
.list { max-height: 440px; overflow: auto; border: 1px solid var(--line); border-radius: 6px; }
.list tr { cursor: pointer; }
.list tr.sel { background: var(--blueBg); }
.list select { width: 100%; }
@media (max-width: 900px) { .review { grid-template-columns: 1fr; } .pmap { height: 320px; } }
</style>
