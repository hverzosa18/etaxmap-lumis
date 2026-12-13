<script setup lang="ts">
import StatusBadge from '@/components/StatusBadge.vue'
import { useBarangays } from '@/composables/useBarangays'
import { formatNumber } from '@/data/reference'
import { useToastStore } from '@/stores/toast'

const toast = useToastStore()

// Filled from the inventory report endpoint (plan Day 75).
const { barangays } = useBarangays()
const rows = () => barangays.value.map((b) => {
  const c = Math.round(b.parcels * 0.09)
  const i = Math.round(b.parcels * 0.02)
  const a = Math.round(b.parcels * 0.11)
  return { ...b, residential: b.parcels - c - i - a, commercial: c, industrial: i, agricultural: a }
})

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
          <div class="mute small">Parcels per barangay and classification, for the Assessor</div>
        </div>
        <button class="btn p" :disabled="!barangays.length" @click="toast.show('Excel export arrives with the inventory report (plan Day 75)')">Export to Excel</button>
      </div>
      <div v-if="!barangays.length" class="empty">No parcels to report yet. The inventory fills in as parcels are imported.</div>
      <div v-else class="scroll">
        <table>
          <thead>
            <tr><th>Barangay</th><th>PSGC</th><th>Residential</th><th>Commercial</th><th>Industrial</th><th>Agricultural</th><th>Total</th></tr>
          </thead>
          <tbody>
            <tr v-for="r in rows()" :key="r.psgc">
              <td><b>{{ r.name }}</b></td>
              <td class="mono">{{ r.psgc }}</td>
              <td>{{ formatNumber(r.residential) }}</td>
              <td>{{ formatNumber(r.commercial) }}</td>
              <td>{{ formatNumber(r.industrial) }}</td>
              <td>{{ formatNumber(r.agricultural) }}</td>
              <td><b>{{ formatNumber(r.parcels) }}</b></td>
            </tr>
          </tbody>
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
</style>
