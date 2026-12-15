<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import StatusBadge from '@/components/StatusBadge.vue'
import { searchAll, type SearchResults } from '@/lib/search'
import { useBuildingStore } from '@/stores/buildings'
import { useParcelStore } from '@/stores/parcels'

/** Search results across the registries (plan Day 72), from the header's search box. */
const route = useRoute()
const router = useRouter()
const parcels = useParcelStore()
const buildingStore = useBuildingStore()

const q = computed(() => (typeof route.query.q === 'string' ? route.query.q.trim() : ''))
const more = ref<string | null>(null)
watch(q, () => (more.value = null))
const query = useQuery({
  queryKey: computed(() => ['search', q.value, more.value]),
  queryFn: () => searchAll(q.value, more.value ? 50 : 8),
  enabled: computed(() => q.value.length >= 2),
  placeholderData: keepPreviousData,
  staleTime: 15_000,
})
const r = computed(() => query.data.value)
const total = computed(() => (r.value ? r.value.parcels.count + r.value.owners.count + r.value.buildings.count + r.value.businesses.count : 0))
const count = (g: { count: number; more: boolean }) => `${g.count}${g.more ? '+' : ''}`
type Key = Exclude<keyof SearchResults, 'q'>
const shown = (key: Key) => r.value?.[key].items.length ?? 0
const hasMore = (key: Key) => !!r.value && (r.value[key].more || r.value[key].count > shown(key))

function openParcel(id: number) {
  parcels.focus(id)
  router.push({ name: 'tax-map' })
}
function openOn(parcelId: number | null, id: number, tab: 'Buildings' | 'Businesses') {
  if (parcelId === null) return
  buildingStore.open(parcelId, id, tab)
  openParcel(parcelId)
}
</script>

<template>
  <div class="page">
    <div class="ptitle">
      <div>
        <h1>Search</h1>
        <div class="mute small">
          <template v-if="q.length < 2">Type at least two letters in the search box above.</template>
          <template v-else-if="query.isPending.value">Searching for “{{ q }}”…</template>
          <template v-else>{{ total ? `${total.toLocaleString()} found` : 'Nothing found' }} for “{{ q }}” · names match even with a small misspelling</template>
        </div>
      </div>
    </div>
    <p v-if="query.isError.value" class="err">The search failed. Try again.</p>

    <div v-if="r" class="sgrid">
      <section class="card">
        <div class="chead"><h2>Parcels</h2><span class="mute small">{{ count(r.parcels) }}</span></div>
        <p v-if="!r.parcels.count" class="mute small none">No parcel by PIN, lot, title or owner.</p>
        <button v-for="p in r.parcels.items" :key="p.id" class="hit" @click="openParcel(p.id)">
          <b class="mono">{{ p.pin ?? 'No PIN' }}</b>
          <StatusBadge v-if="p.retired">Retired</StatusBadge>
          <span>{{ p.owner ?? 'No declared owner' }}</span>
          <span class="mute small">{{ [p.barangay, p.lot_no && `Lot ${p.lot_no}`, p.block_no && `Block ${p.block_no}`, p.title_no].filter(Boolean).join(' · ') }}</span>
        </button>
        <button v-if="hasMore('parcels')" class="lk small" @click="router.push({ name: 'parcels', query: { q } })">See all on the Parcels page</button>
      </section>

      <section class="card">
        <div class="chead"><h2>Owners</h2><span class="mute small">{{ count(r.owners) }}</span></div>
        <p v-if="!r.owners.count" class="mute small none">No owner by name or TIN.</p>
        <button v-for="o in r.owners.items" :key="o.id" class="hit" @click="router.push({ name: 'parcels', query: { owner: o.id, owner_name: o.name } })">
          <b>{{ o.name }}</b>
          <span class="mute small">{{ o.parcels }} {{ o.parcels === 1 ? 'parcel' : 'parcels' }}<template v-if="o.tin"> · TIN <span class="mono">{{ o.tin }}</span></template></span>
        </button>
        <button v-if="hasMore('owners') && !more" class="lk small" @click="more = 'owners'">Show more</button>
      </section>

      <section class="card">
        <div class="chead"><h2>Businesses</h2><span class="mute small">{{ count(r.businesses) }}</span></div>
        <p v-if="!r.businesses.count" class="mute small none">No business by name, owner, BPLS ID or TIN.</p>
        <button v-for="b in r.businesses.items" :key="b.id" class="hit" :disabled="b.parcel_id === null" @click="openOn(b.parcel_id, b.id, 'Businesses')">
          <b>{{ b.name }}</b>
          <StatusBadge v-if="b.permit_status !== 'active'">{{ b.permit_status === 'closed' ? 'Closed' : 'Permit expired' }}</StatusBadge>
          <span class="mute small">{{ [b.owner_name, b.bpls_id, b.address].filter(Boolean).join(' · ') }}</span>
          <span class="mute small">{{ b.pin ? `On ${b.pin}` : b.parcel_id ? 'On a parcel without PIN' : 'Not on a parcel yet' }}</span>
        </button>
        <button v-if="hasMore('businesses') && !more" class="lk small" @click="more = 'businesses'">Show more</button>
      </section>

      <section class="card">
        <div class="chead"><h2>Buildings</h2><span class="mute small">{{ count(r.buildings) }}</span></div>
        <p v-if="!r.buildings.count" class="mute small none">No building by name.</p>
        <button v-for="b in r.buildings.items" :key="b.id" class="hit" @click="openOn(b.parcel_id, b.id, 'Buildings')">
          <b>{{ b.label ?? `Building #${b.id}` }}</b>
          <span class="mute small">{{ b.pin ? `On ${b.pin}` : 'On a parcel without PIN' }}</span>
        </button>
        <button v-if="hasMore('buildings') && !more" class="lk small" @click="more = 'buildings'">Show more</button>
      </section>
    </div>
  </div>
</template>

<style scoped>
.sgrid { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 20px; align-items: start; }
.card { display: grid; padding-bottom: 8px; }
.none { padding: 0 18px 12px; margin: 0; }
.hit { display: grid; gap: 2px; justify-items: start; text-align: left; padding: 10px 18px; border: 0; border-top: 1px solid var(--line); background: none; font: inherit; color: inherit; cursor: pointer; }
.hit:hover:not(:disabled) { background: var(--soft); }
.hit:disabled { cursor: default; }
.lk { justify-self: start; margin: 8px 18px 4px; border: 0; background: none; padding: 0; color: var(--blue); cursor: pointer; text-decoration: underline; font: inherit; }
.err { color: var(--red); }
</style>
