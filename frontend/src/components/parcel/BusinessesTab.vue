<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import BusinessForm from './BusinessForm.vue'
import { errorMessage } from '@/lib/api'
import { listBuildings } from '@/lib/buildings'
import { businessColor, deleteBusiness, fetchBusinessOptions, listBusinesses, searchBusinesses, updateBusiness, type ApiBusiness } from '@/lib/businesses'
import { peso } from '@/lib/machinery'
import { useBuildingStore } from '@/stores/buildings'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

/** A parcel's businesses (plan Day 67), and linking businesses from the BPLS not yet on a parcel. */
const props = defineProps<{ parcelId: number; retired: boolean }>()
const session = useSessionStore()
const toast = useToastStore()
const store = useBuildingStore()
const queryClient = useQueryClient()

const query = useQuery({ queryKey: computed(() => ['businesses', props.parcelId]), queryFn: () => listBusinesses(props.parcelId), staleTime: 30_000 })
const buildings = useQuery({ queryKey: computed(() => ['buildings', props.parcelId]), queryFn: () => listBuildings(props.parcelId), staleTime: 30_000 })
const options = useQuery({ queryKey: ['business-options'], queryFn: fetchBusinessOptions, staleTime: 60_000 })
const items = computed(() => query.data.value ?? [])
const canEdit = computed(() => session.can('businesses.edit') && !props.retired)
const label = (list: 'kinds' | 'statuses', v: string | null) => (v ? (options.data.value?.[list].find((o) => o.value === v)?.label ?? v) : null)
const LINKS: Record<string, string> = { pin: 'matched by PIN', location: 'matched by its GPS position', manual: 'linked by hand' }

const form = ref<{ business: ApiBusiness | null } | null>(null)
const openId = ref<number | null>(null)
watch(
  () => props.parcelId,
  () => {
    form.value = null
    openId.value = null
    linking.value = false
  },
)
// A business clicked on the map opens here.
const list = ref<HTMLElement | null>(null)
watch(
  [() => store.highlightId, items],
  async ([id]) => {
    if (!id || store.openTab !== 'Businesses' || !items.value.some((b) => b.id === id)) return
    openId.value = id
    await nextTick()
    list.value?.querySelector(`[data-id="${id}"]`)?.scrollIntoView({ block: 'nearest' })
  },
  { immediate: true },
)

async function refresh() {
  await queryClient.invalidateQueries({ queryKey: ['businesses'] })
  await queryClient.invalidateQueries({ queryKey: ['business-options'] })
}
async function onSaved() {
  form.value = null
  await refresh()
}
async function remove(b: ApiBusiness) {
  const note = b.source === 'manual' ? '' : ' It comes from the BPLS, so the next import or sync adds it again unless it is removed there too.'
  if (!confirm(`Remove ${b.name}?${note}`)) return
  try {
    await deleteBusiness(b.id)
    toast.show('Business removed')
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The business could not be removed.'))
  }
}
async function unlink(b: ApiBusiness) {
  try {
    await updateBusiness(b.id, b.version, { parcel_id: null })
    toast.show(`${b.name} is no longer on this parcel`)
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The business could not be changed.'))
  }
}

// ------------------------------------------------------------ linking businesses not on a parcel
const linking = ref(false)
const term = ref('')
const found = useQuery({
  queryKey: computed(() => ['businesses', 'unlinked', term.value]),
  queryFn: () => searchBusinesses(term.value, true),
  enabled: linking,
  staleTime: 10_000,
})
async function link(b: ApiBusiness) {
  try {
    await updateBusiness(b.id, b.version, { parcel_id: props.parcelId })
    toast.show(`${b.name} is now on this parcel`)
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The business could not be linked.'))
  }
}
</script>

<template>
  <BusinessForm v-if="form" :parcel-id="parcelId" :business="form.business" :buildings="buildings.data.value ?? []" @saved="onSaved" @cancel="form = null" />
  <div v-else ref="list" class="blist">
    <p v-if="query.isPending.value" class="mute small">Loading businesses…</p>
    <p v-else-if="query.isError.value" class="err small">The businesses could not be loaded.</p>
    <template v-else>
      <p v-if="!items.length" class="mute small empty">No businesses recorded on this parcel yet.</p>
      <article v-for="b in items" :key="b.id" :data-id="b.id" class="biz" :class="{ hl: b.id === store.highlightId && store.openTab === 'Businesses', closed: b.permit_status === 'closed' }">
        <button class="top" :aria-expanded="openId === b.id" @click="openId = openId === b.id ? null : b.id">
          <i class="sw" :style="{ background: businessColor(b.kind) }" />
          <span class="nm">
            <b>{{ b.name }}</b>
            <span class="mute small">{{ b.line_of_business ?? label('kinds', b.kind) }}<template v-if="b.building"> · in {{ b.building }}</template></span>
          </span>
          <span v-if="b.permit_status !== 'active'" class="tag small">{{ label('statuses', b.permit_status) }}</span>
        </button>
        <div v-if="openId === b.id" class="more small">
          <dl>
            <template v-if="b.owner_name"><dt>Owner</dt><dd>{{ b.owner_name }}</dd></template>
            <template v-if="b.tin"><dt>TIN</dt><dd class="mono">{{ b.tin }}</dd></template>
            <template v-if="b.address"><dt>Address</dt><dd>{{ b.address }}</dd></template>
            <dt>Category</dt><dd>{{ label('kinds', b.kind) }}</dd>
            <template v-if="b.bpls_id"><dt>BPLS ID</dt><dd class="mono">{{ b.bpls_id }}</dd></template>
            <template v-if="b.permit_no || b.permit_year"><dt>Permit</dt><dd>{{ [b.permit_no, b.permit_year].filter(Boolean).join(', ') }}</dd></template>
            <template v-if="b.employees !== null"><dt>Employees</dt><dd>{{ b.employees }}</dd></template>
            <template v-if="b.capital !== null"><dt>Capital</dt><dd>{{ peso(b.capital) }}</dd></template>
            <template v-if="b.gross_sales !== null"><dt>Gross sales</dt><dd>{{ peso(b.gross_sales) }}</dd></template>
            <template v-if="b.registered_on"><dt>Registered</dt><dd>{{ b.registered_on }}</dd></template>
            <template v-if="b.remarks"><dt>Remarks</dt><dd class="rem">{{ b.remarks }}</dd></template>
            <dt>Source</dt>
            <dd>
              {{ b.source === 'manual' ? 'Recorded by hand' : b.source === 'api' ? 'BPLS sync' : 'BPLS file' }}<template v-if="b.parcel_link">, {{ LINKS[b.parcel_link] }}</template>
            </dd>
          </dl>
          <div v-if="canEdit" class="acts">
            <button class="btn sm" @click="form = { business: b }">Edit</button>
            <button class="btn sm" @click="unlink(b)">Not on this parcel</button>
            <button class="btn sm danger" @click="remove(b)">Remove</button>
          </div>
        </div>
      </article>

      <div v-if="canEdit" class="adds">
        <button class="btn p" @click="form = { business: null }">Add business</button>
        <button class="btn" :aria-expanded="linking" @click="linking = !linking">
          Link from the BPLS<template v-if="options.data.value?.unlinked"> ({{ options.data.value.unlinked.toLocaleString() }})</template>
        </button>
      </div>
      <p v-else-if="retired" class="mute small">Retired parcels are read-only.</p>

      <section v-if="linking" class="link">
        <p class="mute small">Businesses from the BPLS whose parcel could not be found by PIN or GPS position. Find the one on this parcel by name, owner, address or BPLS ID.</p>
        <input v-model="term" type="search" placeholder="Search businesses not on a parcel" aria-label="Search businesses not on a parcel" />
        <p v-if="found.isPending.value" class="mute small">Searching…</p>
        <p v-else-if="!found.data.value?.data.length" class="mute small">None found.</p>
        <ul v-else>
          <li v-for="u in found.data.value.data" :key="u.id">
            <span class="nm">
              <b>{{ u.name }}</b>
              <span class="mute small">{{ [u.address, u.owner_name, u.bpls_id].filter(Boolean).join(' · ') }}</span>
            </span>
            <button class="btn sm" @click="link(u)">On this parcel</button>
          </li>
          <li v-if="found.data.value.meta.total > found.data.value.data.length" class="mute small">and {{ (found.data.value.meta.total - found.data.value.data.length).toLocaleString() }} more: narrow the search</li>
        </ul>
      </section>
    </template>
  </div>
</template>

<style scoped>
.blist { display: grid; gap: 10px; padding: 10px 0; align-content: start; }
.blist p { margin: 0; }
.empty { padding: 8px 0; }
.biz { display: grid; gap: 6px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 8px; background: var(--card); }
.biz.hl { border-color: var(--navy); box-shadow: 0 0 0 2px color-mix(in srgb, var(--navy) 20%, transparent); }
.biz.closed { opacity: 0.7; }
.top { display: flex; align-items: center; gap: 8px; padding: 0; border: 0; background: none; text-align: left; font: inherit; color: inherit; cursor: pointer; }
.sw { width: 12px; height: 12px; border-radius: 50%; flex: none; }
.nm { display: grid; gap: 2px; flex: 1; min-width: 0; }
.tag { padding: 1px 8px; border-radius: 10px; background: #F2F4F7; color: #344054; flex: none; }
.more { display: grid; gap: 10px; padding-top: 8px; border-top: 1px solid var(--line); }
dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 12px; margin: 0; }
dt { color: var(--mute); }
dd { margin: 0; }
.rem { white-space: pre-line; }
.acts, .adds { display: flex; flex-wrap: wrap; gap: 6px; }
.btn.sm { padding: 4px 10px; font-size: 12px; }
.danger { color: #B42318; border-color: #FDA29B; }
.err { color: var(--red); }
.link { display: grid; gap: 8px; padding: 10px 12px; border: 1px dashed var(--line); border-radius: 8px; }
.link ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; max-height: 260px; overflow: auto; }
.link li { display: flex; align-items: center; gap: 8px; }
</style>
