<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useInfiniteQuery, useQuery, useQueryClient } from '@tanstack/vue-query'
import { useRouter } from 'vue-router'
import StatusBadge from '@/components/StatusBadge.vue'
import { useBarangays } from '@/composables/useBarangays'
import { errorMessage, fieldErrors } from '@/lib/api'
import { assignPin, assignPins, fetchPendingPins, fetchSections, requestPin, type PendingPin } from '@/lib/parcels'
import { useParcelStore } from '@/stores/parcels'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

/** Parcels without a PIN, each with the PIN it would get now (plan Days 38 and 40). */
const router = useRouter()
const store = useParcelStore()
const session = useSessionStore()
const toast = useToastStore()
const queryClient = useQueryClient()
const { barangays } = useBarangays()
const isAssessor = computed(() => session.can('pins.override.approve'))

const barangayId = ref<number | ''>('')
const section = ref<number | ''>('')
watch(barangayId, () => (section.value = ''))
const sections = useQuery({
  queryKey: computed(() => ['sections', barangayId.value]),
  queryFn: () => fetchSections(barangayId.value || null),
  enabled: computed(() => !!barangayId.value),
})

const query = useInfiniteQuery({
  queryKey: computed(() => ['pins', 'pending', barangayId.value, section.value]),
  queryFn: ({ pageParam }) => fetchPendingPins({ barangay_id: barangayId.value || null, section: section.value === '' ? null : section.value, cursor: pageParam }),
  initialPageParam: null as string | null,
  getNextPageParam: (last) => last.meta.next_cursor,
})
const rows = computed(() => query.data.value?.pages.flatMap((p) => p.data) ?? [])
const total = computed(() => query.data.value?.pages[0]?.meta.total ?? 0)
const m2 = (v: number | null) => (v === null ? '—' : `${v.toLocaleString(undefined, { maximumFractionDigits: 2 })} m²`)

async function refresh() {
  await Promise.all([
    queryClient.invalidateQueries({ queryKey: ['pins'] }),
    queryClient.invalidateQueries({ queryKey: ['parcels'] }),
    queryClient.invalidateQueries({ queryKey: ['sections'] }),
  ])
}

// --- Assign the suggested PIN, one or many ---
const busy = ref<number | 'many' | null>(null)
async function assignOne(p: PendingPin) {
  busy.value = p.id
  try {
    const pin = await assignPin(p.id)
    toast.show(`PIN ${pin} assigned`)
    selected.value.delete(p.id)
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The PIN could not be assigned.'))
  } finally {
    busy.value = null
  }
}

const selected = ref(new Set<number>())
const ready = computed(() => rows.value.filter((r) => r.suggested_pin && !r.request))
const allSelected = computed(() => ready.value.length > 0 && ready.value.every((r) => selected.value.has(r.id)))
function toggleAll() {
  selected.value = allSelected.value ? new Set() : new Set(ready.value.map((r) => r.id))
}
function toggle(id: number) {
  const next = new Set(selected.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  selected.value = next
}
async function assignSelected() {
  busy.value = 'many'
  try {
    const result = await assignPins([...selected.value])
    const failed = result.data.filter((r) => r.error)
    toast.show(
      `${result.meta.assigned} ${result.meta.assigned === 1 ? 'PIN' : 'PINs'} assigned` +
        (failed.length ? `; ${failed.length} could not be: ${failed[0]!.error}` : ''),
    )
    selected.value = new Set()
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The PINs could not be assigned.'))
  } finally {
    busy.value = null
  }
}

// --- A PIN typed by hand ---
const typing = ref<number | null>(null)
const typed = ref({ pin: '', reason: '' })
const typedErrors = ref<Record<string, string>>({})
function startTyping(p: PendingPin) {
  typing.value = p.id
  typed.value = { pin: p.suggested_pin ?? '', reason: '' }
  typedErrors.value = {}
}
async function sendTyped(p: PendingPin) {
  busy.value = p.id
  typedErrors.value = {}
  try {
    const r = await requestPin(p.id, typed.value.pin, typed.value.reason)
    toast.show(r.status === 'approved' ? `PIN ${r.pin} set` : `PIN ${r.pin} sent to an Assessor for approval`)
    typing.value = null
    await refresh()
  } catch (e) {
    typedErrors.value = fieldErrors(e)
    if (!Object.keys(typedErrors.value).length) toast.show(errorMessage(e, 'The PIN could not be sent.'))
  } finally {
    busy.value = null
  }
}

function openOnMap(id: number) {
  store.focus(id)
  router.push({ name: 'tax-map' })
}
</script>

<template>
  <div class="chead">
    <div>
      <h2>{{ total.toLocaleString() }} {{ total === 1 ? 'parcel needs' : 'parcels need' }} a PIN</h2>
      <div class="mute small">
        New and drawn parcels, and those made by a split or merge. Each shows the PIN it would get now: the next number in its barangay
        and section. A PIN is never given out twice.
      </div>
    </div>
  </div>
  <div class="filters">
    <select v-model="barangayId" aria-label="Barangay">
      <option value="">All barangays</option>
      <option v-for="b in barangays" :key="b.id" :value="b.id">{{ b.name }}</option>
    </select>
    <select v-model="section" aria-label="Section" :disabled="!barangayId">
      <option value="">All sections</option>
      <option v-for="s in sections.data.value ?? []" :key="s.id" :value="s.number">Section {{ s.number }}{{ s.name ? ` · ${s.name}` : '' }}</option>
    </select>
  </div>

  <div v-if="selected.size" class="bulk">
    <b>{{ selected.size }} selected</b>
    <button class="btn p sm" :disabled="busy !== null" @click="assignSelected">
      {{ busy === 'many' ? 'Assigning…' : `Assign suggested ${selected.size === 1 ? 'PIN' : 'PINs'}` }}
    </button>
    <button class="btn sm" @click="selected = new Set()">Clear</button>
  </div>

  <div v-if="query.isPending.value" class="empty" aria-busy="true">Loading…</div>
  <div v-else-if="query.isError.value" class="empty">
    <b class="ink">The list could not be loaded</b><span>{{ errorMessage(query.error.value) }}</span>
    <button class="btn" @click="query.refetch()">Try again</button>
  </div>
  <div v-else-if="!rows.length" class="empty"><b class="ink">Every parcel{{ barangayId ? ' here' : '' }} has a PIN</b></div>
  <div v-else class="scroll">
    <table>
      <thead>
        <tr>
          <th><input type="checkbox" :checked="allSelected" :disabled="!ready.length" aria-label="Select all with a suggested PIN" @change="toggleAll" /></th>
          <th>Barangay</th><th>Section</th><th>Lot</th><th>Declared owner</th><th>Area</th><th>Suggested PIN</th><th />
        </tr>
      </thead>
      <tbody>
        <template v-for="p in rows" :key="p.id">
          <tr>
            <td>
              <input type="checkbox" :checked="selected.has(p.id)" :disabled="!p.suggested_pin || !!p.request" :aria-label="`Select parcel ${p.id}`" @change="toggle(p.id)" />
            </td>
            <td>{{ p.barangay.name }}</td>
            <td>{{ p.section ?? '—' }}</td>
            <td>{{ p.lot_no ?? '—' }}</td>
            <td>{{ p.owner?.name ?? '—' }}</td>
            <td class="num">{{ p.has_geometry ? m2(p.area_sqm) : 'Not mapped' }}</td>
            <td>
              <template v-if="p.request"><span class="mono">{{ p.request.pin }}</span> <StatusBadge tone="info">Waiting for an Assessor</StatusBadge></template>
              <span v-else-if="p.suggested_pin" class="mono">{{ p.suggested_pin }}</span>
              <span v-else class="why">Cannot make a PIN yet: {{ p.missing.join('; ') }}</span>
            </td>
            <td>
              <div class="acts">
                <button v-if="p.has_geometry" class="btn sm" @click="openOnMap(p.id)">Map</button>
                <button v-if="!p.request" class="btn sm" :disabled="busy !== null" @click="startTyping(p)">Other PIN…</button>
                <button v-if="p.suggested_pin && !p.request" class="btn p sm" :disabled="busy !== null" @click="assignOne(p)">
                  {{ busy === p.id ? 'Assigning…' : 'Assign' }}
                </button>
              </div>
            </td>
          </tr>
          <tr v-if="typing === p.id" class="sub">
            <td />
            <td colspan="7">
              <form class="inline" @submit.prevent="sendTyped(p)">
                <label>PIN <input v-model.trim="typed.pin" class="mono" inputmode="numeric" required :aria-invalid="!!typedErrors.pin" /></label>
                <label style="flex: 1; min-width: 240px">Why this PIN?
                  <input v-model.trim="typed.reason" required minlength="5" maxlength="500" placeholder="e.g. matches the existing tax declaration" :aria-invalid="!!typedErrors.reason" />
                </label>
                <button class="btn p sm" :disabled="busy !== null">{{ isAssessor ? 'Set PIN' : 'Send to an Assessor' }}</button>
                <button type="button" class="btn sm" @click="typing = null">Cancel</button>
              </form>
              <div v-for="(m, k) in typedErrors" :key="k" class="err">{{ m }}</div>
              <div v-if="!isAssessor" class="mute small">An Assessor approves PINs other than the suggested one.</div>
            </td>
          </tr>
        </template>
      </tbody>
    </table>
    <div v-if="query.hasNextPage.value" class="more">
      <button class="btn" :disabled="query.isFetchingNextPage.value" @click="query.fetchNextPage()">{{ query.isFetchingNextPage.value ? 'Loading…' : 'Show more' }}</button>
    </div>
  </div>
</template>

<style scoped>
@import './pins.css';
</style>
