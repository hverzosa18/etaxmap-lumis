<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { useQuery } from '@tanstack/vue-query'
import StatusBadge from '@/components/StatusBadge.vue'
import { formatNumber } from '@/data/reference'
import { useBarangays } from '@/composables/useBarangays'
import { INVENTORY_XLSX, ago, fetchDashboard } from '@/lib/reports'
import { useParcelStore } from '@/stores/parcels'
import { useSessionStore } from '@/stores/session'

/** The home dashboard (plan Day 73): the inventory, data quality and recent changes. */
const router = useRouter()
const session = useSessionStore()
const parcelStore = useParcelStore()
const { barangays } = useBarangays()
const dash = useQuery({ queryKey: ['dashboard'], queryFn: fetchDashboard, staleTime: 60_000, enabled: computed(() => session.can('parcels.view')) })
const d = computed(() => dash.data.value)

const totals = computed(() => ({
  parcels: barangays.value.reduce((s, b) => s + b.parcels, 0),
  noPin: barangays.value.reduce((s, b) => s + b.noPin, 0),
  noGeometry: barangays.value.reduce((s, b) => s + b.noGeometry, 0),
  buildings: barangays.value.reduce((s, b) => s + b.buildings, 0),
  businesses: barangays.value.reduce((s, b) => s + b.businesses, 0),
}))
const pct = (part: number, whole: number) => (whole ? ((part / whole) * 100).toFixed(1) : null)
const mappedPct = computed(() => pct(totals.value.parcels - totals.value.noGeometry, totals.value.parcels))
const coverageColor = (c: number) => (c >= 97 ? 'var(--green)' : c >= 92 ? 'var(--blue)' : 'var(--gold)')

const QUALITY = [
  { key: 'overlaps', title: 'Overlapping parcels', text: 'Pairs of parcels whose insides overlap by more than 1 m²', tone: 'warn' },
  { key: 'area_mismatch', title: 'Area mismatch', text: 'Mapped area more than 10% off the titled area', tone: 'warn' },
  { key: 'duplicate_owners', title: 'Possible duplicate owners', text: 'Owners whose names are nearly the same as another’s', tone: 'warn' },
] as const

function openParcel(id: number | null) {
  if (id === null) return
  parcelStore.focus(id)
  router.push({ name: 'tax-map' })
}
</script>

<template>
  <div class="page">
    <div class="ptitle">
      <div>
        <h1>Dashboard</h1>
        <div class="mute small">Parcel inventory overview · {{ session.lguName }}</div>
      </div>
      <a v-if="session.can('reports.view')" class="btn" :class="{ off: !totals.parcels }" :href="totals.parcels ? INVENTORY_XLSX : undefined" download>Export inventory (Excel)</a>
      <RouterLink class="btn p" to="/tax-map">Open Tax Map</RouterLink>
    </div>

    <div class="kpis">
      <div class="card kpi">
        <span class="mute small">Total parcels</span><b>{{ formatNumber(totals.parcels) }}</b>
        <span class="mute small">{{ barangays.length }} barangays<template v-if="d?.parcels.retired"> · {{ formatNumber(d.parcels.retired) }} retired</template></span>
      </div>
      <div class="card kpi">
        <span class="mute small">With geometry</span><b>{{ formatNumber(totals.parcels - totals.noGeometry) }}</b>
        <span><StatusBadge v-if="mappedPct" tone="ok">{{ mappedPct }}% mapped</StatusBadge><span v-else class="mute small">Nothing mapped yet</span></span>
      </div>
      <div class="card kpi">
        <span class="mute small">Parcels without PIN</span><b>{{ formatNumber(totals.noPin) }}</b>
        <span>
          <RouterLink v-if="totals.noPin && session.can('pins.assign')" to="/pin-assignment" class="plain"><StatusBadge tone="warn">Needs assignment</StatusBadge></RouterLink>
          <span v-else-if="!totals.noPin && totals.parcels" class="mute small">All have a PIN</span>
        </span>
      </div>
      <div class="card kpi">
        <span class="mute small">Buildings</span><b>{{ formatNumber(totals.buildings) }}</b>
        <span class="mute small"><template v-if="d">{{ formatNumber(d.machinery) }} machines · </template>on active parcels</span>
      </div>
      <div class="card kpi">
        <span class="mute small">Businesses on parcels</span><b>{{ formatNumber(d?.businesses.linked ?? totals.businesses) }}</b>
        <span class="mute small">
          <template v-if="d && d.businesses.open > d.businesses.linked">{{ formatNumber(d.businesses.open - d.businesses.linked) }} not on a parcel yet</template>
          <template v-else>From the BPLS and by hand</template>
        </span>
      </div>
    </div>

    <div class="dgrid">
      <div class="card">
        <div class="chead">
          <div>
            <h2>Inventory by barangay</h2>
            <div class="mute small">Active parcels; select a barangay to see its parcels</div>
          </div>
          <RouterLink v-if="session.can('reports.view')" class="btn" to="/reports">By classification</RouterLink>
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
                <tr><th>Barangay</th><th>Parcels</th><th>No PIN</th><th>No geometry</th><th>Buildings</th><th>Businesses</th><th>Mapping coverage</th></tr>
              </thead>
              <tbody>
                <tr v-for="b in barangays" :key="b.id" class="click" @click="router.push({ name: 'parcels' })">
                  <td><b>{{ b.name }}</b></td>
                  <td>{{ formatNumber(b.parcels) }}</td>
                  <td><StatusBadge v-if="b.noPin > 50" tone="warn">{{ formatNumber(b.noPin) }}</StatusBadge><template v-else>{{ b.noPin }}</template></td>
                  <td>{{ formatNumber(b.noGeometry) }}</td>
                  <td>{{ formatNumber(b.buildings) }}</td>
                  <td>{{ formatNumber(b.businesses) }}</td>
                  <td>
                    <template v-if="b.parcels">
                      <span class="bar"><i :style="{ width: b.coverage + '%', background: coverageColor(b.coverage) }" /></span>
                      <b>{{ b.coverage }}%</b>
                    </template>
                    <span v-else class="mute small">No parcels</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="tfoot">
            Total · {{ formatNumber(totals.parcels) }} parcels · {{ formatNumber(totals.noPin) }} without PIN · {{ formatNumber(totals.noGeometry) }} without geometry
          </div>
        </template>
      </div>

      <div class="side">
        <div class="card">
          <div class="chead">
            <h2>Data quality checks</h2>
            <span v-if="d" class="mute small" :title="new Date(d.quality.checked_at).toLocaleString()">Checked {{ ago(d.quality.checked_at) }}</span>
          </div>
          <div class="list">
            <div v-for="q in QUALITY" :key="q.key" class="li">
              <div><b class="small">{{ q.title }}</b><div class="mute small">{{ q.text }}</div></div>
              <StatusBadge v-if="!d">—</StatusBadge>
              <StatusBadge v-else-if="d.quality[q.key]" :tone="q.tone">{{ formatNumber(d.quality[q.key]) }}</StatusBadge>
              <StatusBadge v-else tone="ok">None</StatusBadge>
            </div>
          </div>
        </div>
        <div v-if="d?.activity" class="card">
          <div class="chead"><h2>Recent activity</h2><span class="mute small">Audit log</span></div>
          <div v-if="!d.activity.length" class="mute small none">No activity yet. Changes made by your team will show here.</div>
          <div v-else class="list">
            <div v-for="a in d.activity" :key="a.id" class="li">
              <span class="dot" />
              <div>
                <div class="small">
                  <a v-if="a.parcel_id" href="#" @click.prevent="openParcel(a.parcel_id)">{{ a.what }}</a><template v-else>{{ a.what }}</template>
                  <span v-if="a.fields" class="mute"> ({{ a.fields }} {{ a.fields === 1 ? 'field' : 'fields' }})</span>
                </div>
                <div class="mute tiny">{{ a.who }} · {{ ago(a.when) }}</div>
              </div>
            </div>
          </div>
        </div>
        <div v-else-if="d" class="card">
          <div class="chead"><h2>Records</h2></div>
          <div class="list small">
            <div class="li"><span class="grow">Owners</span><b>{{ formatNumber(d.owners) }}</b></div>
            <div class="li"><span class="grow">Assessed parcels</span><b>{{ formatNumber(d.parcels.assessed) }}</b></div>
            <div class="li"><span class="grow">Documents</span><b>{{ formatNumber(d.documents) }}</b></div>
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
.off { pointer-events: none; opacity: 0.5; }
.dgrid { display: grid; grid-template-columns: minmax(0, 1fr) 380px; gap: 20px; }
.side { display: grid; gap: 20px; align-content: start; }
.bar { height: 8px; border-radius: 4px; background: var(--soft); width: 140px; overflow: hidden; display: inline-block; vertical-align: middle; margin-right: 10px; }
.bar i { display: block; height: 100%; border-radius: 4px; }
.tfoot { padding: 12px 18px; border-top: 1px solid var(--line); font-weight: 600; color: var(--head); font-size: 13px; }
.list { padding: 0 18px 16px; display: grid; gap: 14px; }
.none { padding: 0 18px 18px; }
.li { display: flex; gap: 10px; align-items: center; }
.li > div, .li > .grow { flex: 1; }
.dot { width: 8px; height: 8px; border-radius: 50%; background: var(--gold); align-self: flex-start; margin-top: 7px; flex: none; }
.tiny { font-size: 12px; }
@media (max-width: 1000px) { .dgrid { grid-template-columns: 1fr; } }
</style>
