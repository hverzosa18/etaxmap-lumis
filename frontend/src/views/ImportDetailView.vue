<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useInfiniteQuery, useQuery, useQueryClient } from '@tanstack/vue-query'
import { useRouter } from 'vue-router'
import StatusBadge, { type Tone } from '@/components/StatusBadge.vue'
import ImportMap from '@/components/imports/ImportMap.vue'
import { errorMessage, fieldErrors } from '@/lib/api'
import {
  FORMAT_LABELS, RUNNING, STATUS_LABELS, checkImport, commitImport, deleteImport, fetchImport, fetchImportMap, fetchImportRows, reportUrl,
  type ImportRow, type RowLevel,
} from '@/lib/imports'
import { useToastStore } from '@/stores/toast'

/**
 * One import (plan Week 8): choose layers and columns, check every row, read the report and the
 * review map, then import. The page polls while a background job works on it.
 */
const props = defineProps<{ id: string }>()
const id = computed(() => Number(props.id))
const router = useRouter()
const queryClient = useQueryClient()
const toast = useToastStore()

const query = useQuery({
  queryKey: ['import', id],
  queryFn: () => fetchImport(id.value),
  refetchInterval: (q) => (q.state.data && RUNNING.includes(q.state.data.status) ? 1500 : false),
})
const imp = computed(() => query.data.value)
const running = computed(() => !!imp.value && RUNNING.includes(imp.value.status))
const isAttributes = computed(() => imp.value?.kind === 'attributes')
const percent = computed(() => (imp.value?.progress_total ? Math.min(100, Math.round((imp.value.progress / imp.value.progress_total) * 100)) : 0))

// The mapping form, filled from the import whenever it comes back from the server in "mapping"
// or "validated" (so a re-check starts from what was used last time).
const form = reactive({
  mapping: {} as Record<string, string>,
  layers: [] as string[],
  existing: 'skip' as 'skip' | 'update',
  match_by: 'pin' as 'pin' | 'lot_no',
})
const formErrors = ref<Record<string, string>>({})
const busy = ref(false)
let loadedFor = ''
watch(imp, (i) => {
  if (!i || !['mapping', 'validated'].includes(i.status)) return
  const key = `${i.id}:${i.status}:${i.validated_at}`
  if (key === loadedFor) return
  loadedFor = key
  form.mapping = { ...i.mapping }
  form.layers = i.options.layers ?? i.layers.filter((l) => isAttributes.value || l.shapes > 0).map((l) => l.name)
  form.existing = i.options.existing ?? 'skip'
  form.match_by = i.options.match_by ?? 'pin'
}, { immediate: true })

const columnsInUse = computed(() => new Set(Object.values(form.mapping).filter(Boolean)))
const sample = (column: string | undefined) => imp.value?.columns.find((c) => c.name === column)?.samples.filter(Boolean).join(' · ') ?? ''
const canEditMapping = computed(() => imp.value?.status === 'mapping' || imp.value?.status === 'validated')

async function check() {
  if (!imp.value) return
  busy.value = true
  formErrors.value = {}
  try {
    const mapping = Object.fromEntries(Object.entries(form.mapping).filter(([, v]) => v))
    await checkImport(imp.value.id, { mapping, layers: form.layers, existing: form.existing, match_by: form.match_by })
    await refresh()
  } catch (e) {
    formErrors.value = fieldErrors(e)
    if (!Object.keys(formErrors.value).length) toast.show(errorMessage(e, 'The rows could not be checked.'))
  } finally {
    busy.value = false
  }
}

async function commit() {
  const i = imp.value
  if (!i) return
  const c = i.counts
  const what = [c.create ? `add ${c.create.toLocaleString()} new parcel${c.create === 1 ? '' : 's'}` : '', c.update ? `update ${c.update.toLocaleString()}` : '']
    .filter(Boolean).join(' and ')
  const left = (c.error ?? 0) + (c.skipped ?? 0)
  if (!window.confirm(`Import now? This will ${what}.${left ? ` ${left.toLocaleString()} rows with errors or skipped are left out.` : ''} New parcels start as drafts.`)) return
  busy.value = true
  try {
    await commitImport(i.id)
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The import could not be started.'))
  } finally {
    busy.value = false
  }
}

async function remove() {
  if (!imp.value || !window.confirm(`Delete this import of ${imp.value.original_name}? The uploaded file and its report are removed. Parcels already imported stay.`)) return
  try {
    await deleteImport(imp.value.id)
    await queryClient.invalidateQueries({ queryKey: ['imports'] })
    toast.show('Import deleted.')
    router.push({ name: 'import' })
  } catch (e) {
    toast.show(errorMessage(e, 'The import could not be deleted.'))
  }
}

async function refresh() {
  await Promise.all([
    queryClient.invalidateQueries({ queryKey: ['import', id] }),
    queryClient.invalidateQueries({ queryKey: ['imports'] }),
  ])
}

// The report: rows by level, and the review map. Both reload when a check or import finishes.
const checked = computed(() => ['validated', 'committing', 'committed'].includes(imp.value?.status ?? ''))
const level = ref<RowLevel | 'problems' | ''>('problems')
const stamp = computed(() => `${imp.value?.validated_at}:${imp.value?.status === 'committed'}`)
const rows = useInfiniteQuery({
  queryKey: ['import-rows', id, level, stamp],
  queryFn: ({ pageParam }) => fetchImportRows(id.value, level.value, pageParam),
  initialPageParam: null as string | null,
  getNextPageParam: (last) => last.meta.next_cursor,
  enabled: checked,
})
const rowList = computed<ImportRow[]>(() => rows.data.value?.pages.flatMap((p) => p.data) ?? [])
const mapQuery = useQuery({ queryKey: ['import-map', id, stamp], queryFn: () => fetchImportMap(id.value), enabled: computed(() => checked.value && !isAttributes.value) })
const picked = ref<number | null>(null)
function pickRow(rowNo: number) {
  picked.value = rowNo
  document.getElementById(`row-${rowNo}`)?.scrollIntoView({ block: 'center', behavior: 'smooth' })
}

const LEVEL_TONE: Record<RowLevel, Tone> = { ok: 'ok', warning: 'warn', error: 'bad', skipped: 'neutral' }
const LEVEL_LABEL: Record<RowLevel, string> = { ok: 'OK', warning: 'Warning', error: 'Error', skipped: 'Skipped' }
const STATUS_TONE: Record<string, Tone> = { mapping: 'warn', validated: 'warn', committed: 'ok', failed: 'bad' }
const filters = computed(() => {
  const c = imp.value?.counts ?? {}
  return [
    { key: 'problems', label: 'Errors and warnings', n: (c.error ?? 0) + (c.warning ?? 0) },
    { key: 'error', label: 'Errors', n: c.error ?? 0 },
    { key: 'warning', label: 'Warnings', n: c.warning ?? 0 },
    { key: 'ok', label: 'OK', n: c.ok ?? 0 },
    { key: 'skipped', label: 'Skipped', n: c.skipped ?? 0 },
    { key: '', label: 'All', n: (c.rows ?? 0) - (c.excluded ?? 0) },
  ] as const
})

const FIELD_LABELS = computed(() => Object.fromEntries((imp.value?.fields ?? []).map((f) => [f.key, f.label])))
const show = (v: unknown) => (v === null || v === undefined || v === '' ? '—' : typeof v === 'number' ? v.toLocaleString() : String(v))
/** What the row will set, in parcel-field terms (or old → new for attribute imports). */
function summary(r: ImportRow): Array<[string, string]> {
  if (r.values.changes) return Object.entries(r.values.changes).map(([k, [a, b]]) => [FIELD_LABELS.value[k === 'titled_area_sqm' ? 'titled_area' : k] ?? k, `${show(a)} → ${show(b)}`])
  const v = r.values
  const out: Array<[string, string]> = []
  if (v.pin) out.push(['PIN', String(v.pin)])
  if (v.barangay) out.push(['Barangay', String(v.barangay)])
  if (v.section) out.push(['Section', String(v.section)])
  for (const k of ['lot_no', 'block_no', 'survey_no', 'title_no', 'owner', 'classification', 'remarks']) if (v[k]) out.push([FIELD_LABELS.value[k] ?? k, String(v[k])])
  if (v.titled_area_sqm) out.push(['Titled area', `${show(v.titled_area_sqm)} m²`])
  if (r.area_sqm) out.push(['Mapped area', `${r.area_sqm.toLocaleString()} m²`])
  return out
}
const srsLabel = computed(() => (imp.value?.detected_srs === 'file' ? 'from the file' : imp.value?.detected_srs ?? ''))
</script>

<template>
  <div class="page">
    <div class="ptitle">
      <div>
        <RouterLink :to="{ name: 'import' }" class="back small">‹ Import Data</RouterLink>
        <h1>{{ imp?.original_name ?? 'Import' }}</h1>
        <div v-if="imp" class="mute small">
          {{ FORMAT_LABELS[imp.format] ?? imp.format }} · {{ isAttributes ? 'details for parcels on the map' : 'parcel shapes' }}
          · {{ imp.row_count.toLocaleString() }} rows<template v-if="srsLabel"> · coordinates {{ srsLabel }}</template>
          · uploaded by {{ imp.started_by }}
        </div>
      </div>
      <div v-if="imp" class="acts">
        <StatusBadge :tone="STATUS_TONE[imp.status] ?? 'info'">{{ STATUS_LABELS[imp.status] }}</StatusBadge>
        <button v-if="!running && imp.status !== 'committed'" class="btn d" @click="remove">Delete</button>
      </div>
    </div>

    <div v-if="query.isPending.value" class="card empty" aria-busy="true">Loading…</div>
    <div v-else-if="query.isError.value" class="card empty"><b class="ink">This import could not be loaded</b><span>{{ errorMessage(query.error.value) }}</span></div>
    <template v-else-if="imp">
      <ol class="steps" aria-label="Steps">
        <li :class="{ done: imp.status !== 'uploaded' && imp.status !== 'reading' && imp.status !== 'failed', now: ['uploaded', 'reading', 'failed'].includes(imp.status) }">Read the file</li>
        <li :class="{ done: checked, now: imp.status === 'mapping' || imp.status === 'validating' }">Choose columns and check</li>
        <li :class="{ done: imp.status === 'committed', now: imp.status === 'validated' || imp.status === 'committing' }">Review and import</li>
      </ol>

      <div v-if="running" class="card prog" role="status">
        <b>{{ STATUS_LABELS[imp.status] }}…</b>
        <div class="bar"><i :style="{ width: `${percent}%` }" /></div>
        <span class="mute small">{{ imp.progress_total ? `${imp.progress.toLocaleString()} of ${imp.progress_total.toLocaleString()} rows` : 'Starting' }}. You can leave this page; the work carries on.</span>
      </div>

      <div v-if="imp.error" class="card bad" role="alert"><b>{{ imp.status === 'failed' ? 'The file could not be read.' : 'Something went wrong.' }}</b> {{ imp.error }}
        <span v-if="imp.status === 'failed'"> Delete this import and upload the file again{{ /coordinate system/.test(imp.error) ? ', choosing its coordinate system' : '' }}.</span>
      </div>

      <div v-if="imp.status === 'committed'" class="card good">
        <b>Imported.</b>
        {{ (imp.counts.created ?? 0).toLocaleString() }} new parcels, {{ (imp.counts.updated ?? 0).toLocaleString() }} updated<template v-if="imp.counts.owners_created">, {{ imp.counts.owners_created.toLocaleString() }} new owners</template>.
        <span class="links">
          <RouterLink v-if="imp.counts.created" :to="{ name: 'parcels', query: { import: imp.id } }">See the new parcels</RouterLink>
          <RouterLink :to="{ name: 'tax-map' }">Open the Tax Map</RouterLink>
          <RouterLink v-if="imp.counts.created" :to="{ name: 'pin-assignment' }">Give PINs to parcels without one</RouterLink>
        </span>
      </div>

      <!-- Step 2: layers, columns and options. -->
      <div v-if="canEditMapping || imp.status === 'validating'" class="card">
        <div class="chead"><h2>Choose columns</h2><span class="mute small">Matched by column name; check each one.</span></div>
        <fieldset :disabled="!canEditMapping || busy" class="map-form">
          <div v-if="imp.layers.length > 1" class="grp">
            <b class="small">{{ ['dxf', 'dwg'].includes(imp.format) ? 'CAD layers' : ['xlsx', 'ods'].includes(imp.format) ? 'Sheets' : 'Layers' }} to import</b>
            <label v-for="l in imp.layers" :key="l.name" class="chk">
              <input v-model="form.layers" type="checkbox" :value="l.name" />
              {{ l.name }} <span class="mute small">{{ l.rows.toLocaleString() }} items<template v-if="!isAttributes">, {{ l.shapes.toLocaleString() }} closed shapes</template></span>
            </label>
            <span v-if="formErrors.layers" class="err">{{ formErrors.layers }}</span>
          </div>

          <div class="scroll">
            <table class="cols">
              <thead><tr><th>Parcel field</th><th>Column in the file</th><th>Sample values</th></tr></thead>
              <tbody>
                <tr v-for="f in imp.fields" :key="f.key">
                  <td><b>{{ f.label }}</b><span v-if="isAttributes && f.key === form.match_by" class="mute small"> · used to find the parcel</span></td>
                  <td>
                    <select v-model="form.mapping[f.key]" :aria-label="`Column for ${f.label}`">
                      <option :value="undefined">— not imported —</option>
                      <option v-for="c in imp.columns" :key="c.name" :value="c.name" :disabled="columnsInUse.has(c.name) && form.mapping[f.key] !== c.name">{{ c.name }}</option>
                    </select>
                  </td>
                  <td class="mute small samples">{{ sample(form.mapping[f.key]) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <span v-if="formErrors.mapping" class="err">{{ formErrors.mapping }}</span>

          <div class="grp row">
            <label v-if="isAttributes" class="f">Find each parcel by
              <select v-model="form.match_by"><option value="pin">PIN</option><option value="lot_no">Lot no. (and barangay, if mapped)</option></select>
            </label>
            <label v-else class="f">When a PIN is already on the map
              <select v-model="form.existing"><option value="skip">Skip the row</option><option value="update">Replace that parcel's shape and details</option></select>
            </label>
          </div>
          <div class="acts">
            <button class="btn p" :disabled="busy || !canEditMapping" @click="check">{{ imp.status === 'validated' ? 'Check again' : 'Check rows' }}</button>
            <span class="mute small">Checking saves nothing to your parcels.</span>
          </div>
        </fieldset>
      </div>

      <!-- Step 3: the report. -->
      <template v-if="checked">
        <div class="card">
          <div class="chead">
            <h2>Check results</h2>
            <a class="btn" :href="reportUrl(imp.id)" download>Download report (CSV)</a>
          </div>
          <div class="tiles">
            <div><b>{{ (imp.counts.create ?? 0).toLocaleString() }}</b><span>{{ isAttributes ? 'new' : 'new parcels' }}</span></div>
            <div><b>{{ (imp.counts.update ?? 0).toLocaleString() }}</b><span>{{ isAttributes ? 'parcels to update' : 'parcels to replace' }}</span></div>
            <div class="w"><b>{{ (imp.counts.warning ?? 0).toLocaleString() }}</b><span>with warnings</span></div>
            <div class="e"><b>{{ (imp.counts.error ?? 0).toLocaleString() }}</b><span>errors, left out</span></div>
            <div><b>{{ (imp.counts.skipped ?? 0).toLocaleString() }}</b><span>skipped</span></div>
          </div>
          <div v-if="imp.status === 'validated'" class="acts commit">
            <button class="btn g" :disabled="busy || !((imp.counts.create ?? 0) + (imp.counts.update ?? 0))" @click="commit">
              Import {{ ((imp.counts.create ?? 0) + (imp.counts.update ?? 0)).toLocaleString() }} rows
            </button>
            <span class="mute small">Rows with errors are left out. Warnings are imported as they are; fix them in the file and check again if needed.</span>
          </div>
        </div>

        <div v-if="!isAttributes" class="card">
          <div class="chead"><h2>Review map</h2><span class="mute small">Click a shape to find its row.</span></div>
          <div class="pad"><ImportMap :data="mapQuery.data.value ?? null" @pick="pickRow" /></div>
        </div>

        <div class="card">
          <div class="chead">
            <h2>Rows</h2>
            <div class="seg" role="group" aria-label="Show rows">
              <button v-for="f in filters" :key="f.key" :class="{ on: level === f.key }" @click="level = f.key">{{ f.label }} <span class="mute">{{ f.n.toLocaleString() }}</span></button>
            </div>
          </div>
          <div v-if="rows.isPending.value" class="empty" aria-busy="true">Loading…</div>
          <div v-else-if="!rowList.length" class="empty"><span>No rows here.</span></div>
          <div v-else class="scroll">
            <table>
              <thead><tr><th>Row</th><th>Result</th><th>What it will do</th><th>Notes</th></tr></thead>
              <tbody>
                <tr v-for="r in rowList" :id="`row-${r.row_no}`" :key="r.id" :class="{ hi: picked === r.row_no }">
                  <td>{{ r.row_no }}<div v-if="r.layer" class="mute small">{{ r.layer }}</div></td>
                  <td>
                    <StatusBadge :tone="LEVEL_TONE[r.level]">{{ LEVEL_LABEL[r.level] }}</StatusBadge>
                    <div class="mute small">{{ r.action === 'create' ? 'New parcel' : r.action === 'update' ? `Update ${r.parcel_pin ?? 'parcel'}` : 'Not imported' }}</div>
                  </td>
                  <td><dl class="kv"><template v-for="[k, v] in summary(r)" :key="k"><dt>{{ k }}</dt><dd>{{ v }}</dd></template></dl></td>
                  <td><ul class="msgs"><li v-for="(m, n) in r.messages" :key="n" :class="m.level">{{ m.text }}</li></ul></td>
                </tr>
              </tbody>
            </table>
            <div v-if="rows.hasNextPage.value" class="more"><button class="btn" :disabled="rows.isFetchingNextPage.value" @click="rows.fetchNextPage()">Show more rows</button></div>
          </div>
        </div>
      </template>
    </template>
  </div>
</template>

<style scoped>
.back { color: var(--blue); text-decoration: none; }
.acts { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
.steps { display: flex; gap: 8px; list-style: none; padding: 0; margin: 0 0 14px; counter-reset: s; flex-wrap: wrap; }
.steps li { counter-increment: s; padding: 6px 12px; border-radius: 99px; background: var(--soft); color: var(--mute); font-size: 12px; font-weight: 600; }
.steps li::before { content: counter(s) '. '; }
.steps li.now { background: var(--blueBg); color: var(--blue); }
.steps li.done { background: var(--greenBg); color: var(--green); }
.steps li.done::before { content: '✓ '; }
.prog { padding: 16px 18px; display: grid; gap: 8px; }
.bar { height: 8px; background: var(--soft); border-radius: 99px; overflow: hidden; }
.bar i { display: block; height: 100%; background: var(--blue); transition: width 0.4s; }
.bad, .good { padding: 14px 18px; font-size: 13px; line-height: 1.5; }
.bad { background: var(--redBg); color: var(--red); }
.good { background: var(--greenBg); color: var(--head); }
.links { display: flex; gap: 16px; flex-wrap: wrap; margin-top: 6px; }
.links a { color: var(--blue); font-weight: 600; }
.map-form { border: 0; padding: 0 18px 18px; margin: 0; display: grid; gap: 14px; min-width: 0; }
.grp { display: flex; flex-wrap: wrap; gap: 8px 18px; align-items: center; }
.chk { display: flex; gap: 6px; align-items: center; font-size: 13px; }
.cols select { height: 34px; border: 1px solid var(--line); border-radius: 6px; padding: 0 8px; min-width: 220px; }
.cols td { vertical-align: middle; }
.samples { max-width: 360px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.f { display: grid; gap: 4px; font-size: 12px; font-weight: 600; color: var(--head); }
.f select { height: 38px; border: 1px solid var(--line); border-radius: 6px; padding: 0 10px; font-weight: 400; min-width: 300px; }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px; padding: 0 18px 14px; }
.tiles div { background: var(--soft); border-radius: 6px; padding: 10px 12px; display: grid; }
.tiles b { font-size: 22px; color: var(--head); }
.tiles span { font-size: 12px; color: var(--mute); }
.tiles .w b { color: var(--amber); }
.tiles .e b { color: var(--red); }
.commit { padding: 0 18px 18px; }
.pad { padding: 0 18px 18px; }
.seg { display: flex; gap: 4px; flex-wrap: wrap; }
.seg button { border: 1px solid var(--line); background: none; border-radius: 99px; padding: 4px 10px; font-size: 12px; cursor: pointer; color: var(--head); }
.seg button.on { background: var(--navy); border-color: var(--navy); color: #fff; }
.seg button.on .mute { color: #dfe6f0; }
.kv { display: grid; grid-template-columns: auto 1fr; gap: 2px 10px; margin: 0; font-size: 12px; }
.kv dt { color: var(--mute); }
.kv dd { margin: 0; }
.msgs { margin: 0; padding-left: 16px; font-size: 12px; line-height: 1.45; }
.msgs .error { color: var(--red); }
.msgs .warning { color: var(--amber); }
.msgs .info { color: var(--mute); }
tr.hi { background: var(--blueBg); }
td { vertical-align: top; }
.more { padding: 12px; text-align: center; }
.ink { color: var(--ink); }
.err { color: var(--red); font-size: 12px; }
</style>
