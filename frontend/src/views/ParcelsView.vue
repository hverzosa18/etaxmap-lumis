<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import StatusBadge from '@/components/StatusBadge.vue'
import { CLASSIFICATIONS, areaSqm, type AssessStatus, type ClassCode } from '@/data/reference'
import { assessTone } from '@/lib/status'
import { useParcelStore } from '@/stores/parcels'
import { useToastStore } from '@/stores/toast'

const router = useRouter()
const store = useParcelStore()
const toast = useToastStore()

const q = ref('')
const cls = ref<ClassCode | ''>('')
const status = ref<AssessStatus | ''>('')
const STATUSES: AssessStatus[] = ['Assessed', 'For appraisal', 'Unassessed', 'Draft']

const rows = computed(() =>
  store.search(q.value).filter((p) => (!cls.value || p.cls === cls.value) && (!status.value || p.assess === status.value)),
)

function open(id: number) {
  store.select(id)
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
      <button class="btn" :disabled="!store.parcels.length" @click="toast.show('Exports to GeoJSON, Shapefile, KML, CSV and Excel arrive on plan Day 46')">Export</button>
    </div>
    <div class="card">
      <div class="chead"><h2>{{ rows.length }} of {{ store.parcels.length }} parcels</h2></div>
      <div class="filters">
        <input v-model="q" placeholder="Search PIN, owner or lot no." aria-label="Search parcels" />
        <select v-model="cls" aria-label="Classification">
          <option value="">All classes</option>
          <option v-for="(v, k) in CLASSIFICATIONS" :key="k" :value="k">{{ v.name }}</option>
        </select>
        <select v-model="status" aria-label="Status">
          <option value="">All statuses</option>
          <option v-for="s in STATUSES" :key="s">{{ s }}</option>
        </select>
      </div>
      <div v-if="!store.parcels.length" class="empty">
        <b class="ink">No parcels yet</b>
        <span>Parcels are added by importing your existing tax map or drawing them on the Tax Map.</span>
      </div>
      <div v-else class="scroll">
        <table>
          <thead>
            <tr><th>PIN</th><th>Lot / Block</th><th>Declared owner</th><th>Class</th><th>Area</th><th>Assessment</th><th>Tax status</th></tr>
          </thead>
          <tbody>
            <tr v-for="p in rows" :key="p.id" class="click" @click="open(p.id)">
              <td class="mono"><template v-if="p.pin">{{ p.pin }}</template><StatusBadge v-else tone="warn">No PIN</StatusBadge></td>
              <td>{{ p.lot }}</td>
              <td>{{ p.owner }}</td>
              <td>{{ CLASSIFICATIONS[p.cls].name }}</td>
              <td>{{ areaSqm(p.ring).toFixed(2) }} m²</td>
              <td><StatusBadge :tone="assessTone[p.assess]">{{ p.assess }}</StatusBadge></td>
              <td>{{ p.tax }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<style scoped>
.filters { display: flex; gap: 10px; flex-wrap: wrap; padding: 0 18px 16px; }
.filters input,
.filters select { height: 40px; border: 1px solid var(--line); border-radius: 6px; padding: 0 12px; background: var(--card); font-size: 16px; }
.filters input { flex: 1; min-width: 200px; }
.ink { color: var(--ink); }
</style>
