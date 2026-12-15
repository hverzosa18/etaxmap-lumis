<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useInfiniteQuery } from '@tanstack/vue-query'
import { useRoute, useRouter } from 'vue-router'
import ExportDialog from '@/components/ExportDialog.vue'
import MachineryImportDialog from '@/components/MachineryImportDialog.vue'
import BusinessImportDialog from '@/components/BusinessImportDialog.vue'
import StatusBadge from '@/components/StatusBadge.vue'
import { CLASSIFICATIONS, NOT_CLASSIFIED } from '@/data/reference'
import { errorMessage } from '@/lib/api'
import { ASSESSMENT_LABELS, assessLabel, listParcels, taxLabel, type AssessmentCode, type ParcelFilters } from '@/lib/parcels'
import { assessTone } from '@/lib/status'
import { useBarangays } from '@/composables/useBarangays'
import { useLgu } from '@/composables/useLgu'
import { useParcelStore } from '@/stores/parcels'
import { useSessionStore } from '@/stores/session'

const router = useRouter()
const route = useRoute()
const store = useParcelStore()
const session = useSessionStore()
const { barangays } = useBarangays()
const { lgu } = useLgu()

const classes = computed(
  () => lgu.value?.config.classifications ?? Object.entries(CLASSIFICATIONS).map(([code, v]) => ({ code, name: v.name, color: v.color })),
)
const className = (code: string | null) => (code === null ? NOT_CLASSIFIED : (classes.value.find((c) => c.code === code)?.name ?? code))
const canSeeTax = computed(() => session.can('tax.view'))

// The search box waits for a pause in typing; the dropdowns apply at once.
const q = ref(typeof route.query.q === 'string' ? route.query.q : '')
const fromImport = Number(route.query.import) || ''
const ofOwner = Number(route.query.owner) || ''
const ownerName = typeof route.query.owner_name === 'string' ? route.query.owner_name : ''
const filters = reactive<ParcelFilters>({ q: q.value.trim(), barangay_id: '', classification: '', assessment_status: '', import: fromImport, owner_id: ofOwner })
let timer: ReturnType<typeof setTimeout> | undefined
watch(q, (v) => {
  clearTimeout(timer)
  timer = setTimeout(() => (filters.q = v.trim()), 300)
})

const PAGE = 50
const query = useInfiniteQuery({
  queryKey: computed(() => ['parcels', 'list', { ...filters }]),
  queryFn: ({ pageParam }) => listParcels(filters, pageParam, PAGE),
  initialPageParam: null as string | null,
  getNextPageParam: (last) => last.next_cursor,
  staleTime: 30_000,
})
const rows = computed(() => query.data.value?.pages.flatMap((p) => p.data) ?? [])
const filtered = computed(() => Object.values(filters).some((v) => v !== '' && v != null))
const STATUSES = Object.keys(ASSESSMENT_LABELS) as AssessmentCode[]
const m2 = (v: number | null) => (v === null ? '—' : `${v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} m²`)

// Export (plan Day 46) uses the list's filters, typed search included.
const exporting = ref(false)
const importingMachinery = ref(false)
const importingBusinesses = ref(false)
const exportSummary = computed(() =>
  filtered.value ? `The ${rows.value.length.toLocaleString()}${query.hasNextPage.value ? '+' : ''} parcels matching the current search and filters.` : 'All parcels of your LGU (retired ones left out).',
)

function open(id: number) {
  store.focus(id)
  router.push({ name: 'tax-map' })
}
</script>

<template>
  <div class="page">
    <div class="ptitle">
      <div>
        <h1>Parcels</h1>
        <div class="mute small">Parcel registry · select a row to open it on the map</div>
      </div>
      <div class="tacts">
        <button v-if="session.can('businesses.edit')" class="btn" @click="importingBusinesses = true">Import businesses</button>
        <button v-if="session.can('machinery.edit')" class="btn" @click="importingMachinery = true">Import machinery</button>
        <button class="btn" :disabled="!rows.length" @click="exporting = true">Export</button>
      </div>
    </div>
    <div class="card">
      <div class="chead">
        <h2>{{ rows.length.toLocaleString() }}{{ query.hasNextPage.value ? '+' : '' }} parcels{{ filtered ? ' match' : '' }}</h2>
        <button v-if="filters.import" class="btn" @click="filters.import = ''; router.replace({ query: {} })">From import #{{ filters.import }} ✕</button>
        <button v-if="filters.owner_id" class="btn" @click="filters.owner_id = ''; router.replace({ query: {} })">Owner: {{ ownerName || `#${filters.owner_id}` }} ✕</button>
      </div>
      <div class="filters">
        <input v-model="q" type="search" placeholder="Search PIN, owner, lot or title no." aria-label="Search parcels" />
        <select v-model="filters.barangay_id" aria-label="Barangay">
          <option value="">All barangays</option>
          <option v-for="b in barangays" :key="b.id" :value="b.id">{{ b.name }}</option>
        </select>
        <select v-model="filters.classification" aria-label="Classification">
          <option value="">All classes</option>
          <option v-for="c in classes" :key="c.code" :value="c.code">{{ c.name }}</option>
          <option value="none">{{ NOT_CLASSIFIED }}</option>
        </select>
        <select v-model="filters.assessment_status" aria-label="Assessment status">
          <option value="">All statuses</option>
          <option v-for="s in STATUSES" :key="s" :value="s">{{ ASSESSMENT_LABELS[s] }}</option>
        </select>
      </div>

      <div v-if="query.isPending.value" class="empty" aria-busy="true">Loading parcels…</div>
      <div v-else-if="query.isError.value" class="empty">
        <b class="ink">Parcels could not be loaded</b>
        <span>{{ errorMessage(query.error.value) }}</span>
        <button class="btn" @click="query.refetch()">Try again</button>
      </div>
      <div v-else-if="!rows.length && !filtered" class="empty">
        <b class="ink">No parcels yet</b>
        <span>Parcels are added by importing your existing tax map or drawing them on the Tax Map.</span>
      </div>
      <div v-else-if="!rows.length" class="empty">
        <b class="ink">No parcel matches these filters</b>
      </div>
      <div v-else class="scroll">
        <table>
          <thead>
            <tr>
              <th>PIN</th><th>Barangay</th><th>Lot / Block</th><th>Declared owner</th><th>Class</th><th>Area</th><th>Assessment</th>
              <th v-if="canSeeTax">Tax status</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="p in rows" :key="p.id" class="click" tabindex="0" @click="open(p.id)" @keydown.enter="open(p.id)">
              <td class="mono"><template v-if="p.pin">{{ p.pin }}</template><StatusBadge v-else tone="warn">No PIN</StatusBadge></td>
              <td>{{ p.barangay?.name }}</td>
              <td>{{ [p.lot_no, p.block_no].filter(Boolean).join(' / ') || '—' }}</td>
              <td>{{ p.owner?.name ?? '—' }}</td>
              <td>{{ className(p.classification) }}</td>
              <td class="num">{{ p.has_geometry ? m2(p.area_sqm) : 'Not mapped' }}</td>
              <td><StatusBadge :tone="assessTone[assessLabel(p.assessment_status)]">{{ assessLabel(p.assessment_status) }}</StatusBadge></td>
              <td v-if="canSeeTax">{{ taxLabel(p.tax_status) }}</td>
            </tr>
          </tbody>
        </table>
        <div v-if="query.hasNextPage.value" class="more">
          <button class="btn" :disabled="query.isFetchingNextPage.value" @click="query.fetchNextPage()">
            {{ query.isFetchingNextPage.value ? 'Loading…' : `Show ${PAGE} more` }}
          </button>
        </div>
      </div>
    </div>
    <ExportDialog v-model:open="exporting" :filters="{ ...filters }" :summary="exportSummary" />
    <MachineryImportDialog v-model:open="importingMachinery" />
    <BusinessImportDialog v-model:open="importingBusinesses" />
  </div>
</template>

<style scoped>
.tacts { display: flex; gap: 8px; }
.filters { display: flex; gap: 10px; flex-wrap: wrap; padding: 0 18px 16px; }
.filters input,
.filters select { height: 40px; border: 1px solid var(--line); border-radius: 6px; padding: 0 12px; background: var(--card); font-size: 16px; }
.filters input { flex: 1; min-width: 200px; }
.ink { color: var(--ink); }
.num { text-align: right; white-space: nowrap; }
.more { display: flex; justify-content: center; padding: 16px; border-top: 1px solid var(--line); }
</style>
