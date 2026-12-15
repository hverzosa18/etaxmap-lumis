<script setup lang="ts">
import { computed } from 'vue'
import { useQuery } from '@tanstack/vue-query'
import StatusBadge from '@/components/StatusBadge.vue'
import { formatNumber } from '@/data/reference'
import { INVENTORY_XLSX, fetchInventory, hectares } from '@/lib/reports'

/** Reports (plan Day 75): the parcel inventory by barangay now; the rest in Phases 7–8. */
const query = useQuery({ queryKey: ['reports', 'inventory'], queryFn: fetchInventory, staleTime: 60_000 })
const report = computed(() => query.data.value)
// Classification columns that hold at least one parcel, so unused codes do not widen the table.
const classes = computed(() => report.value?.classes.filter((c) => (report.value?.totals.by_class[c.code] ?? 0) > 0) ?? [])

const LATER = [
  { title: 'Assessment roll by barangay', text: 'All taxable parcels with assessed values', phase: 'Phase 7' },
  { title: 'Tax mapping progress', text: 'Parcels mapped per week and per barangay', phase: 'Phase 7' },
  { title: 'Delinquency list', text: 'From the Treasurer’s payment status sync', phase: 'Phase 8' },
  { title: 'DILG / DICT exports', text: 'Standard formats for national agencies', phase: 'Phase 8' },
]
</script>

<template>
  <div class="page">
    <div class="ptitle">
      <div>
        <h1>Reports</h1>
        <div class="mute small">Parcel inventory is part of the MVP; the rest arrive in Phases 7–8</div>
      </div>
    </div>
    <div class="card">
      <div class="chead">
        <div>
          <h2>Parcel inventory by barangay</h2>
          <div class="mute small">
            Active parcels per barangay and classification, for the Assessor<template v-if="report"> · as of {{ new Date(report.generated_at).toLocaleString() }}</template>
          </div>
        </div>
        <a class="btn p" :class="{ off: !report?.totals.parcels }" :href="report?.totals.parcels ? INVENTORY_XLSX : undefined" download>Export to Excel</a>
      </div>
      <div v-if="query.isPending.value" class="empty">Counting parcels…</div>
      <div v-else-if="query.isError.value" class="empty">The inventory could not be loaded.</div>
      <div v-else-if="!report?.rows.length" class="empty">No barangays yet. Add them in LGU Settings.</div>
      <div v-else-if="!report.totals.parcels" class="empty">No parcels to report yet. The inventory fills in as parcels are imported.</div>
      <div v-else class="scroll">
        <table>
          <thead>
            <tr>
              <th>Barangay</th><th>PSGC</th>
              <th v-for="c in classes" :key="c.code" class="n">{{ c.name }}</th>
              <th class="n">Total</th><th class="n">Mapped</th><th class="n">Without PIN</th><th class="n">Mapped area (ha)</th><th class="n">Buildings</th><th class="n">Businesses</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in report.rows" :key="r.id">
              <td><b>{{ r.name }}</b></td>
              <td class="mono">{{ r.psgc_code ?? '—' }}</td>
              <td v-for="c in classes" :key="c.code" class="n">{{ formatNumber(r.by_class[c.code] ?? 0) }}</td>
              <td class="n"><b>{{ formatNumber(r.parcels) }}</b></td>
              <td class="n">{{ formatNumber(r.mapped) }}</td>
              <td class="n">{{ formatNumber(r.parcels - r.with_pin) }}</td>
              <td class="n">{{ hectares(r.mapped_area_sqm) }}</td>
              <td class="n">{{ formatNumber(r.buildings) }}</td>
              <td class="n">{{ formatNumber(r.businesses) }}</td>
            </tr>
          </tbody>
          <tfoot>
            <tr>
              <th>Total</th><th />
              <th v-for="c in classes" :key="c.code" class="n">{{ formatNumber(report.totals.by_class[c.code] ?? 0) }}</th>
              <th class="n">{{ formatNumber(report.totals.parcels) }}</th>
              <th class="n">{{ formatNumber(report.totals.mapped) }}</th>
              <th class="n">{{ formatNumber(report.totals.parcels - report.totals.with_pin) }}</th>
              <th class="n">{{ hectares(report.totals.mapped_area_sqm) }}</th>
              <th class="n">{{ formatNumber(report.totals.buildings) }}</th>
              <th class="n">{{ formatNumber(report.totals.businesses) }}</th>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
    <div class="rgrid">
      <div v-for="r in LATER" :key="r.title" class="card rcard">
        <b>{{ r.title }}</b><span class="mute small">{{ r.text }}</span><span><StatusBadge>{{ r.phase }}</StatusBadge></span>
      </div>
    </div>
  </div>
</template>

<style scoped>
.rgrid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; }
.rcard { padding: 16px 18px; display: grid; gap: 8px; align-content: start; }
.n { text-align: right; white-space: nowrap; }
tfoot th { border-top: 2px solid var(--line); color: var(--head); }
.off { pointer-events: none; opacity: 0.5; }
</style>
