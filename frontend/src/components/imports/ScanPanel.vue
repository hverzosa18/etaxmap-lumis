<script setup lang="ts">
import { computed, ref } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import StatusBadge, { type Tone } from '@/components/StatusBadge.vue'
import { errorMessage, fieldErrors } from '@/lib/api'
import type { SourceSrs } from '@/lib/imports'
import { deleteScan, listScans, renameScan, scanWorking, uploadScan, type MapScan, type ScanStatus } from '@/lib/scans'
import { useToastStore } from '@/stores/toast'

/**
 * Scanned maps (plan Day 48): a georeferenced cadastral sheet is cut into map tiles and shown on
 * the Tax Map under the parcels, to trace or check against.
 */
defineProps<{ srsOptions: SourceSrs[] }>()
const queryClient = useQueryClient()
const toast = useToastStore()

const query = useQuery({
  queryKey: ['scans'],
  queryFn: listScans,
  refetchInterval: (q) => (q.state.data?.some(scanWorking) ? 2000 : false),
})
const scans = computed(() => query.data.value ?? [])

const file = ref<File | null>(null)
const name = ref('')
const srs = ref('')
const uploading = ref<number | null>(null)
const error = ref('')
const input = ref<HTMLInputElement | null>(null)

async function upload() {
  if (!file.value) return
  uploading.value = 0
  error.value = ''
  try {
    await uploadScan(file.value, name.value, srs.value || null, (p) => (uploading.value = p))
    file.value = null
    name.value = ''
    srs.value = ''
    if (input.value) input.value.value = ''
    await queryClient.invalidateQueries({ queryKey: ['scans'] })
  } catch (e) {
    const f = fieldErrors(e)
    error.value = f.file ?? f.name ?? f.source_srs ?? errorMessage(e, 'The scan could not be uploaded.')
  } finally {
    uploading.value = null
  }
}

async function rename(s: MapScan) {
  const next = window.prompt('Name of this scan', s.name)?.trim()
  if (!next || next === s.name) return
  try {
    await renameScan(s.id, next)
    await queryClient.invalidateQueries({ queryKey: ['scans'] })
  } catch (e) {
    toast.show(errorMessage(e, 'The scan could not be renamed.'))
  }
}

async function remove(s: MapScan) {
  if (!window.confirm(`Remove the scan "${s.name}" from the map? Its tiles are deleted; upload the file again to bring it back.`)) return
  try {
    await deleteScan(s.id)
    await queryClient.invalidateQueries({ queryKey: ['scans'] })
  } catch (e) {
    toast.show(errorMessage(e, 'The scan could not be removed.'))
  }
}

const TONE: Record<ScanStatus, Tone> = { uploaded: 'info', processing: 'info', ready: 'ok', failed: 'bad' }
const LABEL: Record<ScanStatus, string> = { uploaded: 'Waiting', processing: 'Making map tiles', ready: 'On the map', failed: 'Could not be used' }
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString(undefined, { dateStyle: 'medium' }) : '')
</script>

<template>
  <div class="card">
    <div class="chead">
      <div>
        <h2>Scanned maps</h2>
        <div class="mute small">Old tax map sheets and survey plans shown under the parcels on the Tax Map, with an opacity slider. They are pictures: nothing is read from them.</div>
      </div>
    </div>
    <div class="up">
      <label class="f grow">Scan
        <input ref="input" type="file" accept=".tif,.tiff,.zip" @change="file = ($event.target as HTMLInputElement).files?.[0] ?? null" />
        <small class="mute">A GeoTIFF, or a zip with a .jpg, .png or .tif and its world file (.jgw, .pgw, .tfw). Up to 200 MB.</small>
      </label>
      <label class="f">Name <input v-model="name" maxlength="120" placeholder="e.g. Sheet 12, Greenhills (1985)" /></label>
      <label class="f">Coordinate system
        <select v-model="srs">
          <option value="">From the file</option>
          <option v-for="o in srsOptions" :key="o.code" :value="o.code">{{ o.label }} ({{ o.code }})</option>
        </select>
      </label>
      <button class="btn p" :disabled="!file || uploading !== null" @click="upload">{{ uploading !== null ? `Uploading… ${uploading}%` : 'Upload scan' }}</button>
    </div>
    <p v-if="error" class="err" role="alert">{{ error }}</p>

    <div v-if="scans.length" class="scroll">
      <table>
        <thead><tr><th>Scan</th><th>Status</th><th>Uploaded</th><th /></tr></thead>
        <tbody>
          <tr v-for="s in scans" :key="s.id">
            <td><b>{{ s.name }}</b><div class="mute small">{{ s.original_name }}</div></td>
            <td>
              <StatusBadge :tone="TONE[s.status]">{{ LABEL[s.status] }}</StatusBadge>
              <div v-if="s.status === 'ready'" class="mute small">Zoom {{ s.min_zoom }}–{{ s.max_zoom }} · {{ s.tile_count.toLocaleString() }} tiles</div>
              <div v-if="s.error" class="err small">{{ s.error }}</div>
            </td>
            <td>{{ s.uploaded_by }}<div class="mute small">{{ when(s.created_at) }}</div></td>
            <td class="num">
              <RouterLink v-if="s.status === 'ready'" class="btn sm" :to="{ name: 'tax-map', query: { scan: s.id } }">View on map</RouterLink>
              <button class="btn sm" @click="rename(s)">Rename</button>
              <button v-if="!scanWorking(s)" class="btn sm d" @click="remove(s)">Remove</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<style scoped>
.up { padding: 0 18px 14px; display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
.f { display: grid; gap: 4px; font-size: 12px; font-weight: 600; color: var(--head); }
.f.grow { flex: 1 1 280px; }
.f input:not([type='file']), .f select { height: 38px; border: 1px solid var(--line); border-radius: 6px; padding: 0 10px; font-weight: 400; min-width: 220px; }
.f input[type='file'] { font-weight: 400; }
.err { color: var(--red); margin: 0 18px 12px; font-size: 13px; }
.num { text-align: right; white-space: nowrap; display: flex; gap: 6px; justify-content: flex-end; }
</style>
