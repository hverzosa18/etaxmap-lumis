<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink } from 'vue-router'
import BoundaryImportPanel from './BoundaryImportPanel.vue'
import StatusBadge from '@/components/StatusBadge.vue'
import { useBarangays } from '@/composables/useBarangays'
import { useSessionStore } from '@/stores/session'

const session = useSessionStore()
const { barangays } = useBarangays()
const uploading = ref(false)
const withBoundary = () => barangays.value.filter((b) => b.hasBoundary).length
const traced = () => barangays.value.filter((b) => b.boundarySource === 'traced').length
</script>

<template>
  <BoundaryImportPanel v-if="uploading" @close="uploading = false" />
  <div class="chead">
    <div>
      <h2>Barangays</h2>
      <div class="mute small">
        {{ barangays.length }} barangays · {{ withBoundary() }} with a boundary on the map<template v-if="traced()">
          · {{ traced() }} traced from parcels: upload the official boundary file to replace them</template>
      </div>
    </div>
    <button v-if="session.can('barangays.manage') && !uploading" class="btn p" @click="uploading = true">Upload boundaries</button>
  </div>
  <div v-if="!barangays.length" class="empty">No barangays yet. A platform administrator can import them from the PSA PSGC list.</div>
  <div v-else class="scroll">
    <table>
      <thead><tr><th>PSGC</th><th>Barangay</th><th>Boundary</th><th v-if="session.can('barangays.manage')"><span class="sr">Actions</span></th></tr></thead>
      <tbody>
        <tr v-for="b in barangays" :key="b.id">
          <td class="mono">{{ b.psgc || '—' }}</td><td><b>{{ b.name }}</b></td>
          <td>
            <StatusBadge v-if="b.boundarySource === 'traced'" tone="warn" title="Drawn from the barangay's parcels. Upload the official boundary to replace it.">Traced (provisional)</StatusBadge>
            <StatusBadge v-else-if="b.boundarySource === 'drawn'" tone="ok" title="Corrected on the Tax Map. Earlier outlines are kept with it.">Edited on map</StatusBadge>
            <StatusBadge v-else :tone="b.hasBoundary ? 'ok' : 'warn'">{{ b.hasBoundary ? 'Uploaded' : 'Not uploaded' }}</StatusBadge>
          </td>
          <td v-if="session.can('barangays.manage')">
            <RouterLink class="btn sm" :to="{ path: '/tax-map', query: { outline: b.id } }">{{ b.hasBoundary ? 'Edit outline' : 'Draw outline' }}</RouterLink>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
.sm { padding: 2px 10px; font-size: 12px; white-space: nowrap; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
</style>
