<script setup lang="ts">
import { computed, ref } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { useRouter } from 'vue-router'
import StatusBadge from '@/components/StatusBadge.vue'
import { useBarangays } from '@/composables/useBarangays'
import { errorMessage, fieldErrors } from '@/lib/api'
import { createSection, deleteSection, fetchSections, traceSections, updateSection, type ApiSection } from '@/lib/parcels'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

/** Tax map sections inside each barangay (plan Day 39). The section number is part of the PIN. */
const router = useRouter()
const session = useSessionStore()
const toast = useToastStore()
const queryClient = useQueryClient()
const { barangays } = useBarangays()
const canEdit = computed(() => session.can('parcels.geometry.edit'))

const barangayId = ref<number | ''>('')
const query = useQuery({ queryKey: computed(() => ['sections', barangayId.value || 'all']), queryFn: () => fetchSections(barangayId.value || null) })
const refresh = () => queryClient.invalidateQueries({ queryKey: ['sections'] })

const busy = ref(false)
async function trace() {
  busy.value = true
  try {
    const r = await traceSections()
    toast.show(`${r.created} new ${r.created === 1 ? 'section' : 'sections'}, ${r.traced} ${r.traced === 1 ? 'outline' : 'outlines'} traced from parcels`)
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'Sections could not be traced.'))
  } finally {
    busy.value = false
  }
}

// --- Add a section, then draw its outline on the map ---
const adding = ref(false)
const form = ref({ barangay_id: '' as number | '', number: '' as number | '', name: '' })
const errors = ref<Record<string, string>>({})
async function add() {
  errors.value = {}
  try {
    const s = await createSection({ barangay_id: Number(form.value.barangay_id), number: Number(form.value.number), name: form.value.name.trim() || null })
    toast.show(`Section ${s.number} added. Draw its outline on the map.`)
    adding.value = false
    await refresh()
    drawOutline(s)
  } catch (e) {
    errors.value = fieldErrors(e)
    if (!Object.keys(errors.value).length) toast.show(errorMessage(e, 'The section could not be added.'))
  }
}

async function rename(s: ApiSection) {
  const name = window.prompt(`Name for section ${s.number} of ${s.barangay} (optional)`, s.name ?? '')
  if (name === null) return
  try {
    await updateSection(s.id, { name: name.trim() || null })
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The section could not be renamed.'))
  }
}

async function remove(s: ApiSection) {
  if (!window.confirm(`Remove section ${s.number} of ${s.barangay}?`)) return
  try {
    await deleteSection(s.id)
    toast.show('Section removed')
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The section could not be removed.'))
  }
}

function drawOutline(s: ApiSection) {
  router.push({ name: 'tax-map', query: { section: String(s.id) } })
}
</script>

<template>
  <div class="chead">
    <div>
      <h2>Sections</h2>
      <div class="mute small">
        Index map divisions inside each barangay. A parcel's section is part of its PIN; drawn parcels take the section their outline lies
        in. Outlines traced from parcels are provisional until redrawn.
      </div>
    </div>
    <template v-if="canEdit">
      <button class="btn" :disabled="busy" @click="trace">{{ busy ? 'Tracing…' : 'Trace from parcels' }}</button>
      <button class="btn p" @click="adding = !adding; form.barangay_id = barangayId">Add section</button>
    </template>
  </div>
  <form v-if="adding" class="filters inline" @submit.prevent="add">
    <label>Barangay
      <select v-model="form.barangay_id" required :aria-invalid="!!errors.barangay_id">
        <option value="" disabled>Choose</option>
        <option v-for="b in barangays" :key="b.id" :value="b.id">{{ b.name }}</option>
      </select>
    </label>
    <label>Number <input v-model.number="form.number" type="number" min="1" max="9999" required style="width: 100px" :aria-invalid="!!errors.number" /></label>
    <label style="flex: 1; min-width: 200px">Name (optional) <input v-model="form.name" maxlength="100" /></label>
    <button class="btn p">Add and draw outline</button>
    <button type="button" class="btn" @click="adding = false">Cancel</button>
    <div v-for="(m, k) in errors" :key="k" class="err" style="width: 100%">{{ m }}</div>
  </form>
  <div class="filters">
    <select v-model="barangayId" aria-label="Barangay">
      <option value="">All barangays</option>
      <option v-for="b in barangays" :key="b.id" :value="b.id">{{ b.name }}</option>
    </select>
  </div>
  <div v-if="query.isPending.value" class="empty" aria-busy="true">Loading…</div>
  <div v-else-if="query.isError.value" class="empty"><b class="ink">Sections could not be loaded</b><span>{{ errorMessage(query.error.value) }}</span></div>
  <div v-else-if="!query.data.value?.length" class="empty">
    <b class="ink">No sections yet</b>
    <span>Trace them from the section numbers your parcels carry, or add them one by one.</span>
  </div>
  <div v-else class="scroll">
    <table>
      <thead><tr><th>Barangay</th><th>Section</th><th>Name</th><th class="num">Parcels</th><th class="num">Without PIN</th><th>Outline</th><th /></tr></thead>
      <tbody>
        <tr v-for="s in query.data.value" :key="s.id">
          <td>{{ s.barangay }}</td>
          <td class="mono">{{ String(s.number).padStart(2, '0') }}</td>
          <td>{{ s.name ?? '—' }}</td>
          <td class="num">{{ s.parcels.toLocaleString() }}</td>
          <td class="num">{{ s.without_pin.toLocaleString() }}</td>
          <td>
            <StatusBadge v-if="s.boundary_source === 'drawn'" tone="ok">Drawn</StatusBadge>
            <StatusBadge v-else-if="s.boundary_source === 'traced'" tone="warn">Traced</StatusBadge>
            <StatusBadge v-else tone="neutral">None</StatusBadge>
          </td>
          <td>
            <div class="acts">
              <button class="btn sm" @click="drawOutline(s)">{{ canEdit ? (s.has_boundary ? 'Edit outline' : 'Draw outline') : 'Map' }}</button>
              <button v-if="canEdit" class="btn sm" @click="rename(s)">Rename</button>
              <button v-if="canEdit && !s.parcels" class="btn d sm" @click="remove(s)">Remove</button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
@import './pins.css';
.inline select { height: 36px; border: 1px solid var(--line); border-radius: 6px; padding: 0 10px; }
</style>
