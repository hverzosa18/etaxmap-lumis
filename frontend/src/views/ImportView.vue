<script setup lang="ts">
import { computed, ref } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { useRouter } from 'vue-router'
import StatusBadge, { type Tone } from '@/components/StatusBadge.vue'
import ScanPanel from '@/components/imports/ScanPanel.vue'
import { errorMessage, fieldErrors } from '@/lib/api'
import { ACCEPT, FORMAT_LABELS, RUNNING, STATUS_LABELS, isTable, listImports, mayNeedSrs, uploadImport, type ImportStatus } from '@/lib/imports'

/**
 * Import Data (plan Week 8): upload a file, then follow each import through reading, column
 * mapping, checking and importing. Nothing reaches the parcels before the last step.
 */
const router = useRouter()
const queryClient = useQueryClient()

const query = useQuery({
  queryKey: ['imports'],
  queryFn: listImports,
  // Poll while any import is being worked on in the background.
  refetchInterval: (q) => (q.state.data?.data.some((i) => RUNNING.includes(i.status)) ? 2000 : false),
})
const imports = computed(() => query.data.value?.data ?? [])
const srsOptions = computed(() => query.data.value?.meta.source_srs ?? [])

const file = ref<File | null>(null)
const srs = ref('')
const uploading = ref<number | null>(null)
const error = ref('')
const dragging = ref(false)

function pick(f: File | undefined | null) {
  file.value = f ?? null
  error.value = ''
  srs.value = ''
}

async function upload() {
  if (!file.value) return
  uploading.value = 0
  error.value = ''
  try {
    const started = await uploadImport(file.value, srs.value || null, (p) => (uploading.value = p))
    await queryClient.invalidateQueries({ queryKey: ['imports'] })
    router.push({ name: 'import-detail', params: { id: started.id } })
  } catch (e) {
    const fields = fieldErrors(e)
    error.value = fields.file ?? fields.source_srs ?? errorMessage(e, 'The file could not be uploaded.')
  } finally {
    uploading.value = null
  }
}

const open = (id: number) => router.push({ name: 'import-detail', params: { id } })

const TONE: Record<ImportStatus, Tone> = {
  uploaded: 'info', reading: 'info', mapping: 'warn', validating: 'info', validated: 'warn', committing: 'info', committed: 'ok', failed: 'bad',
}
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '')
const size = (bytes: number) => (bytes > 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.ceil(bytes / 1024)} KB`)
const isZip = (name: string) => /\.zip$/i.test(name)
</script>

<template>
  <div class="page">
    <div class="ptitle">
      <div>
        <h1>Import Data</h1>
        <div class="mute small">Bring in your tax map and records. Each file is read and checked first; nothing is saved until you choose Import.</div>
      </div>
    </div>

    <div class="card">
      <div class="chead"><h2>Upload a file</h2></div>
      <div class="up">
        <label
          class="drop"
          :class="{ over: dragging, has: file }"
          @dragover.prevent="dragging = true"
          @dragleave="dragging = false"
          @drop.prevent="dragging = false; pick($event.dataTransfer?.files[0])"
        >
          <input type="file" :accept="ACCEPT" class="sr" @change="pick(($event.target as HTMLInputElement).files?.[0])" />
          <template v-if="file">
            <b>{{ file.name }}</b>
            <span class="mute small">{{ size(file.size) }} · {{ isTable(file.name) ? 'details for parcels already on the map' : 'parcel shapes' }} · click to choose another file</span>
          </template>
          <template v-else>
            <b>Drop a file here, or click to choose one</b>
            <span class="mute small">
              Parcel shapes: zipped Shapefile, GeoJSON, KML, GeoPackage, or a DXF/DWG drawing.
              Details for parcels already on the map: CSV, Excel (.xlsx) or OpenDocument (.ods). Up to 200 MB.
            </span>
          </template>
        </label>
        <div v-if="file" class="opts">
          <label v-if="mayNeedSrs(file.name)" class="f">Coordinate system
            <select v-model="srs">
              <option value="">{{ isZip(file.name) ? 'From the .prj file in the zip' : 'Choose…' }}</option>
              <option v-for="o in srsOptions" :key="o.code" :value="o.code">{{ o.label }} ({{ o.code }})</option>
            </select>
            <small class="mute">
              {{ isZip(file.name) ? 'Needed only if the Shapefile has no .prj file.' : 'CAD drawings do not say it. Metro Manila maps are usually PRS92 zone 3.' }}
            </small>
          </label>
          <div class="acts">
            <button class="btn p" :disabled="uploading !== null" @click="upload">{{ uploading !== null ? `Uploading… ${uploading}%` : 'Upload and read' }}</button>
            <button class="btn" :disabled="uploading !== null" @click="pick(null)">Clear</button>
          </div>
        </div>
        <p v-if="error" class="err" role="alert">{{ error }}</p>
      </div>
    </div>

    <div class="card">
      <div class="chead"><h2>Imports</h2></div>
      <div v-if="query.isPending.value" class="empty" aria-busy="true">Loading…</div>
      <div v-else-if="query.isError.value" class="empty"><b class="ink">Imports could not be loaded</b><span>{{ errorMessage(query.error.value) }}</span></div>
      <div v-else-if="!imports.length" class="empty"><b class="ink">No imports yet</b><span>Upload a file above to start.</span></div>
      <div v-else class="scroll">
        <table>
          <thead><tr><th>File</th><th>Type</th><th>Status</th><th class="num">Rows</th><th>Started</th><th /></tr></thead>
          <tbody>
            <tr v-for="i in imports" :key="i.id" class="click" tabindex="0" @click="open(i.id)" @keydown.enter="open(i.id)">
              <td><b>{{ i.original_name }}</b></td>
              <td>{{ FORMAT_LABELS[i.format] ?? i.format }}</td>
              <td>
                <StatusBadge :tone="TONE[i.status]">{{ STATUS_LABELS[i.status] }}</StatusBadge>
                <span v-if="RUNNING.includes(i.status) && i.progress_total" class="mute small"> {{ Math.round((i.progress / i.progress_total) * 100) }}%</span>
                <div v-if="i.status === 'committed'" class="mute small">{{ i.counts.created ?? 0 }} new, {{ i.counts.updated ?? 0 }} updated</div>
              </td>
              <td class="num">{{ i.row_count.toLocaleString() }}</td>
              <td>{{ i.started_by }}<div class="mute small">{{ when(i.created_at) }}</div></td>
              <td class="num"><span class="lk">Open ›</span></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <ScanPanel :srs-options="srsOptions" />
  </div>
</template>

<style scoped>
.up { padding: 0 18px 18px; display: grid; gap: 12px; }
.drop { position: relative; display: grid; gap: 4px; justify-items: center; text-align: center; padding: 28px 20px; border: 2px dashed var(--line); border-radius: 8px; cursor: pointer; background: var(--soft); }
.drop.over { border-color: var(--blue); background: var(--blueBg); }
.drop.has { border-style: solid; }
.sr { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
.opts { display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-end; }
.opts .f { display: grid; gap: 4px; font-size: 12px; font-weight: 600; color: var(--head); min-width: 320px; }
.opts select { height: 40px; border: 1px solid var(--line); border-radius: 6px; padding: 0 10px; font-weight: 400; }
.acts { display: flex; gap: 8px; }
.err { color: var(--red); margin: 0; font-size: 13px; }
.num { text-align: right; white-space: nowrap; }
.lk { color: var(--blue); font-weight: 600; }
.ink { color: var(--ink); }
</style>
