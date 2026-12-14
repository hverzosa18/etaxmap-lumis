<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { errorMessage } from '@/lib/api'
import { deleteExport, downloadUrl, isWorking, listExports, startExport, type ExportFormat, type ParcelExport } from '@/lib/exports'
import { useToastStore } from '@/stores/toast'

/**
 * Export the Parcels list (plan Day 46): pick a format; the file is written in the background
 * with the list's current filters and kept a week for download.
 */
const props = defineProps<{ filters: Record<string, string | number | undefined>; summary: string }>()
const open = defineModel<boolean>('open', { required: true })
const queryClient = useQueryClient()
const toast = useToastStore()

const dialog = ref<HTMLDialogElement | null>(null)
watch(open, (on) => (on ? dialog.value?.showModal() : dialog.value?.close()), { flush: 'post' })

const query = useQuery({
  queryKey: ['exports'],
  queryFn: listExports,
  enabled: open,
  refetchInterval: (q) => (q.state.data?.data.some(isWorking) ? 1500 : false),
})
const formats = computed(() => query.data.value?.meta.formats ?? [])
const exports = computed(() => query.data.value?.data ?? [])

const HINTS: Record<ExportFormat, string> = {
  geojson: 'Shapes and details, for QGIS and web maps.',
  shapefile: 'Shapes and details, for ArcGIS, QGIS and AutoCAD Map. Column names are cut to 10 letters.',
  kml: 'Shapes for Google Earth. Parcels without a shape are left out.',
  csv: 'Details only, one row per parcel.',
  xlsx: 'Details only, one row per parcel.',
}
const format = ref<ExportFormat>('xlsx')
const busy = ref(false)

const cleanFilters = computed(() =>
  Object.fromEntries(Object.entries(props.filters).filter(([, v]) => v !== '' && v != null)) as Record<string, string | number>,
)

async function start() {
  busy.value = true
  try {
    await startExport(format.value, cleanFilters.value)
    await queryClient.invalidateQueries({ queryKey: ['exports'] })
  } catch (e) {
    toast.show(errorMessage(e, 'The export could not be started.'))
  } finally {
    busy.value = false
  }
}

async function remove(e: ParcelExport) {
  try {
    await deleteExport(e.id)
    await queryClient.invalidateQueries({ queryKey: ['exports'] })
  } catch (err) {
    toast.show(errorMessage(err, 'The export could not be removed.'))
  }
}

const size = (bytes: number) => (bytes > 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`)
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '')
</script>

<template>
  <dialog ref="dialog" class="dlg" aria-labelledby="export-title" @close="open = false">
    <div class="dh">
      <h2 id="export-title">Export parcels</h2>
      <button class="x" aria-label="Close" @click="open = false">✕</button>
    </div>
    <p class="mute small">{{ summary }}</p>

    <fieldset class="fmts">
      <legend class="sr">Format</legend>
      <label v-for="f in formats" :key="f.key" class="fmt" :class="{ on: format === f.key }">
        <input v-model="format" type="radio" name="format" :value="f.key" />
        <span><b>{{ f.label }}</b><small class="mute">{{ HINTS[f.key] }}</small></span>
      </label>
    </fieldset>
    <div class="acts">
      <button class="btn p" :disabled="busy || !formats.length" @click="start">{{ busy ? 'Starting…' : 'Export' }}</button>
      <span class="mute small">The file is written in the background and kept for 7 days.</span>
    </div>

    <h3 v-if="exports.length">Your recent exports</h3>
    <ul v-if="exports.length" class="list">
      <li v-for="e in exports" :key="e.id">
        <div class="grow">
          <b>{{ e.format_label }}</b>
          <span class="mute small">
            {{ when(e.created_at) }}
            <template v-if="e.status === 'ready'"> · {{ e.row_count.toLocaleString() }} parcels · {{ size(e.size) }}</template>
            <template v-else-if="isWorking(e)"> · writing the file…</template>
          </span>
          <span v-if="e.status === 'failed'" class="err small">{{ e.error }}</span>
        </div>
        <a v-if="e.status === 'ready'" class="btn" :href="downloadUrl(e.id)" :download="e.file_name ?? ''">Download</a>
        <span v-else-if="isWorking(e)" class="spin" aria-label="Working" />
        <button v-if="!isWorking(e)" class="btn d" :aria-label="`Remove export ${e.id}`" @click="remove(e)">Remove</button>
      </li>
    </ul>
  </dialog>
</template>

<style scoped>
.dlg { margin: auto; width: min(560px, calc(100vw - 32px)); border: 1px solid var(--line); border-radius: 10px; padding: 20px 22px; background: var(--card); color: var(--ink); box-shadow: 0 12px 40px #0003; }
.dlg::backdrop { background: #0f172a66; }
.dh { display: flex; align-items: center; justify-content: space-between; }
.dh h2 { margin: 0; font-size: 18px; color: var(--head); }
.x { border: 0; background: none; font-size: 16px; cursor: pointer; color: var(--mute); padding: 6px; }
.fmts { border: 0; padding: 0; margin: 12px 0; display: grid; gap: 6px; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
.fmt { display: flex; gap: 10px; align-items: flex-start; border: 1px solid var(--line); border-radius: 6px; padding: 9px 12px; cursor: pointer; }
.fmt.on { border-color: var(--blue); background: var(--blueBg); }
.fmt input { margin-top: 3px; accent-color: var(--navy); }
.fmt span { display: grid; gap: 2px; font-size: 13px; }
.acts { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
h3 { font-size: 13px; color: var(--head); margin: 18px 0 6px; }
.list { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; max-height: 260px; overflow: auto; }
.list li { display: flex; gap: 8px; align-items: center; border-top: 1px solid var(--line); padding-top: 6px; }
.grow { flex: 1; display: grid; gap: 1px; font-size: 13px; min-width: 0; }
.err { color: var(--red); }
.spin { width: 16px; height: 16px; border: 2px solid var(--line); border-top-color: var(--blue); border-radius: 50%; animation: spin 0.8s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
</style>
