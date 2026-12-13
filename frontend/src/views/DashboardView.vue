<script setup lang="ts">
import { computed, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import StatusBadge from '@/components/StatusBadge.vue'
import { formatNumber, type HistoryEntry } from '@/data/reference'
import { useBarangays } from '@/composables/useBarangays'
import { useToastStore } from '@/stores/toast'
import { useSessionStore } from '@/stores/session'

const router = useRouter()
const toast = useToastStore()
const session = useSessionStore()

// Filled from the API: barangays (plan Day 13), inventory counts (Day 73), audit log (Day 26).
const { barangays } = useBarangays()
const activity = ref<HistoryEntry[]>([])

const totals = computed(() => ({
  parcels: barangays.value.reduce((s, b) => s + b.parcels, 0),
  noPin: barangays.value.reduce((s, b) => s + b.noPin, 0),
  noGeometry: barangays.value.reduce((s, b) => s + b.noGeometry, 0),
  buildings: barangays.value.reduce((s, b) => s + b.buildings, 0),
}))
const mappedPct = computed(() =>
  totals.value.parcels ? (((totals.value.parcels - totals.value.noGeometry) / totals.value.parcels) * 100).toFixed(1) : null,
)
const coverageColor = (c: number) => (c >= 97 ? 'var(--green)' : c >= 92 ? 'var(--blue)' : 'var(--gold)')
</script>

<template>
  <div class="page">
    <div class="ptitle">
      <div>
        <h1>Dashboard</h1>
        <div class="mute small">Parcel inventory overview · {{ session.lguName }}</div>
      </div>
      <button class="btn" :disabled="!totals.parcels" @click="toast.show('Inventory export arrives with the parcel inventory report')">
        Export inventory (Excel)
      </button>
      <RouterLink class="btn p" to="/tax-map">Open Tax Map</RouterLink>
    </div>

    <div class="kpis">
      <div class="card kpi">
        <span class="mute small">Total parcels</span><b>{{ formatNumber(totals.parcels) }}</b>
        <span class="mute small">{{ barangays.length }} barangays</span>
      </div>
      <div class="card kpi">
        <span class="mute small">With geometry</span><b>{{ formatNumber(totals.parcels - totals.noGeometry) }}</b>
        <span><StatusBadge v-if="mappedPct" tone="ok">{{ mappedPct }}% mapped</StatusBadge><span v-else class="mute small">Nothing mapped yet</span></span>
      </div>
      <div class="card kpi">
        <span class="mute small">Parcels without PIN</span><b>{{ formatNumber(totals.noPin) }}</b>
        <span><RouterLink v-if="totals.noPin" to="/pin-assignment" class="plain"><StatusBadge tone="warn">Needs assignment</StatusBadge></RouterLink></span>
      </div>
      <div class="card kpi">
        <span class="mute small">Buildings</span><b>{{ formatNumber(totals.buildings) }}</b>
        <span class="mute small">Linked to parcels</span>
      </div>
      <div class="card kpi">
        <span class="mute small">Businesses linked</span><b>0</b>
        <span class="mute small">From BPLS import</span>
      </div>
    </div>

    <div class="dgrid">
      <div class="card">
        <div class="chead">
          <div>
            <h2>Inventory by barangay</h2>
            <div class="mute small">Select a barangay to open it on the tax map</div>
          </div>
        </div>
        <div v-if="!barangays.length" class="empty">
          <b class="ink">No barangays yet</b>
          <span>Add your barangays in LGU Settings, then import your tax map to see the inventory here.</span>
          <RouterLink class="btn" to="/lgu-settings">Open LGU Settings</RouterLink>
        </div>
        <template v-else>
          <div class="scroll">
            <table>
              <thead>
                <tr><th>Barangay</th><th>Parcels</th><th>No PIN</th><th>No geometry</th><th>Buildings</th><th>Mapping coverage</th></tr>
              </thead>
              <tbody>
                <tr v-for="b in barangays" :key="b.psgc" class="click" @click="router.push('/tax-map')">
                  <td><b>{{ b.name }}</b></td>
                  <td>{{ formatNumber(b.parcels) }}</td>
                  <td><StatusBadge v-if="b.noPin > 50" tone="warn">{{ b.noPin }}</StatusBadge><template v-else>{{ b.noPin }}</template></td>
                  <td>{{ b.noGeometry }}</td>
                  <td>{{ formatNumber(b.buildings) }}</td>
                  <td>
                    <span class="bar"><i :style="{ width: b.coverage + '%', background: coverageColor(b.coverage) }" /></span>
                    <b>{{ b.coverage }}%</b>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="tfoot">
            Total · {{ formatNumber(totals.parcels) }} parcels · {{ totals.noPin }} without PIN · {{ totals.noGeometry }} without geometry
          </div>
        </template>
      </div>

      <div class="side">
        <div class="card">
          <div class="chead"><h2>Data quality checks</h2></div>
          <div class="list">
            <div class="li"><div><b class="small">Overlapping parcels</b><div class="mute small">Checked once parcels are mapped</div></div><StatusBadge>—</StatusBadge></div>
            <div class="li"><div><b class="small">Area mismatch</b><div class="mute small">Mapped area vs. titled area</div></div><StatusBadge>—</StatusBadge></div>
            <div class="li"><div><b class="small">Duplicate owners</b><div class="mute small">Likely duplicate owner records</div></div><StatusBadge>—</StatusBadge></div>
          </div>
        </div>
        <div class="card">
          <div class="chead"><h2>Recent activity</h2><span class="mute small">Audit log</span></div>
          <div v-if="!activity.length" class="mute small none">No activity yet. Changes made by your team will show here.</div>
          <div v-else class="list">
            <div v-for="(a, i) in activity" :key="i" class="li">
              <span class="dot" />
              <div>
                <div class="small">{{ a.what }}</div>
                <div class="mute tiny">{{ a.who }} · {{ a.when }}</div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 16px; }
.kpi { padding: 16px 18px; display: grid; gap: 4px; }
.kpi b { font-size: 28px; color: var(--head); line-height: 1.2; }
.plain { text-decoration: none; }
.ink { color: var(--ink); }
.dgrid { display: grid; grid-template-columns: minmax(0, 1fr) 380px; gap: 20px; }
.side { display: grid; gap: 20px; align-content: start; }
.bar { height: 8px; border-radius: 4px; background: var(--soft); width: 140px; overflow: hidden; display: inline-block; vertical-align: middle; margin-right: 10px; }
.bar i { display: block; height: 100%; border-radius: 4px; }
.tfoot { padding: 12px 18px; border-top: 1px solid var(--line); font-weight: 600; color: var(--head); font-size: 13px; }
.list { padding: 0 18px 16px; display: grid; gap: 14px; }
.none { padding: 0 18px 18px; }
.li { display: flex; gap: 10px; align-items: center; }
.li > div { flex: 1; }
.dot { width: 8px; height: 8px; border-radius: 50%; background: var(--gold); align-self: flex-start; margin-top: 7px; flex: none; }
.tiny { font-size: 12px; }
@media (max-width: 1000px) { .dgrid { grid-template-columns: 1fr; } }
</style>
