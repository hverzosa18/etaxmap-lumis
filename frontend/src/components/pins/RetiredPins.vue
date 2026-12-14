<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useInfiniteQuery } from '@tanstack/vue-query'
import { useRouter } from 'vue-router'
import { useBarangays } from '@/composables/useBarangays'
import { errorMessage } from '@/lib/api'
import { fetchRetiredPins } from '@/lib/parcels'
import { useParcelStore } from '@/stores/parcels'

/** PINs of parcels replaced by a split or merge (plan Day 40): kept, never given out again. */
const router = useRouter()
const store = useParcelStore()
const { barangays } = useBarangays()
const barangayId = ref<number | ''>('')
const q = ref('')
const search = ref('')
let timer: ReturnType<typeof setTimeout> | undefined
watch(q, (v) => {
  clearTimeout(timer)
  timer = setTimeout(() => (search.value = v.trim()), 300)
})

const query = useInfiniteQuery({
  queryKey: computed(() => ['pins', 'retired', barangayId.value, search.value]),
  queryFn: ({ pageParam }) => fetchRetiredPins({ barangay_id: barangayId.value || null, q: search.value, cursor: pageParam }),
  initialPageParam: null as string | null,
  getNextPageParam: (last) => last.meta.next_cursor,
})
const rows = computed(() => query.data.value?.pages.flatMap((p) => p.data) ?? [])
const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString(undefined, { dateStyle: 'medium' }) : '')
const m2 = (v: number | null) => (v === null ? '—' : `${v.toLocaleString(undefined, { maximumFractionDigits: 2 })} m²`)

function open(id: number) {
  store.focus(id)
  router.push({ name: 'tax-map' })
}
</script>

<template>
  <div class="chead">
    <div>
      <h2>Retired PINs</h2>
      <div class="mute small">Parcels replaced by a split or merge keep their PIN and shape here. Their PINs are never given out again.</div>
    </div>
  </div>
  <div class="filters">
    <input v-model="q" type="search" placeholder="Search PIN" aria-label="Search retired PINs" />
    <select v-model="barangayId" aria-label="Barangay">
      <option value="">All barangays</option>
      <option v-for="b in barangays" :key="b.id" :value="b.id">{{ b.name }}</option>
    </select>
  </div>
  <div v-if="query.isPending.value" class="empty" aria-busy="true">Loading…</div>
  <div v-else-if="query.isError.value" class="empty"><b class="ink">Retired PINs could not be loaded</b><span>{{ errorMessage(query.error.value) }}</span></div>
  <div v-else-if="!rows.length" class="empty"><b class="ink">No PIN has been retired{{ search || barangayId ? ' here' : ' yet' }}</b></div>
  <div v-else class="scroll">
    <table>
      <thead><tr><th>PIN</th><th>Barangay</th><th>Section</th><th>Area</th><th>Retired</th><th>Replaced by</th></tr></thead>
      <tbody>
        <tr v-for="r in rows" :key="r.id">
          <td class="mono">{{ r.pin ?? `Draft #${r.id}` }}</td>
          <td>{{ r.barangay.name }}</td>
          <td>{{ r.section ?? '—' }}</td>
          <td class="num">{{ m2(r.area_sqm) }}</td>
          <td>{{ date(r.retired_at) }} · {{ r.kind === 'merge' ? 'merged' : r.kind === 'retired' ? 'retired' : 'split' }}</td>
          <td>
            <div class="acts" style="justify-content: flex-start">
              <button v-for="c in r.children" :key="c.id" class="btn sm mono" @click="open(c.id)">{{ c.pin ?? `New parcel #${c.id}` }}</button>
              <span v-if="r.kind === 'retired'" class="small">{{ r.reason ?? 'No reason given' }}</span>
              <button v-if="r.kind === 'retired'" class="btn sm" @click="open(r.id)">Open</button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
    <div v-if="query.hasNextPage.value" class="more">
      <button class="btn" :disabled="query.isFetchingNextPage.value" @click="query.fetchNextPage()">Show more</button>
    </div>
  </div>
</template>

<style scoped>
@import './pins.css';
</style>
