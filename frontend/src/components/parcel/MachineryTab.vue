<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import MachineryForm from './MachineryForm.vue'
import { errorMessage } from '@/lib/api'
import { listBuildings } from '@/lib/buildings'
import { deleteMachinery, fetchMachinery, fetchMachineryOptions, listMachinery, peso, type ApiMachinery } from '@/lib/machinery'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

/** A parcel's machinery and each machine's depreciated value (plan Days 62-63). */
const props = defineProps<{ parcelId: number; retired: boolean }>()
const session = useSessionStore()
const toast = useToastStore()
const queryClient = useQueryClient()

const query = useQuery({ queryKey: computed(() => ['machinery', props.parcelId]), queryFn: () => listMachinery(props.parcelId), staleTime: 30_000 })
const buildings = useQuery({ queryKey: computed(() => ['buildings', props.parcelId]), queryFn: () => listBuildings(props.parcelId), staleTime: 30_000 })
const options = useQuery({ queryKey: ['machinery-options'], queryFn: fetchMachineryOptions, staleTime: Infinity })
const items = computed(() => query.data.value ?? [])
const canEdit = computed(() => session.can('machinery.edit') && !props.retired)
const settings = computed(() => options.data.value?.depreciation)

const label = (list: 'kinds' | 'statuses' | 'conditions', v: string | null) => (v ? (options.data.value?.[list].find((o) => o.value === v)?.label ?? v) : null)
const total = computed(() => items.value.reduce((s, m) => s + m.valuation.value, 0))
const date = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString(undefined, { dateStyle: 'medium' })

const form = ref<{ machine: ApiMachinery | null } | null>(null)
const openId = ref<number | null>(null)
watch(
  () => props.parcelId,
  () => {
    form.value = null
    openId.value = null
  },
)
// The depreciation table is loaded for the machine opened.
const detail = useQuery({
  queryKey: computed(() => ['machinery', 'one', openId.value]),
  queryFn: () => fetchMachinery(openId.value!),
  enabled: computed(() => openId.value !== null),
  staleTime: 30_000,
})

async function refresh() {
  await queryClient.invalidateQueries({ queryKey: ['machinery'] })
}
async function onSaved() {
  form.value = null
  await refresh()
}
async function remove(m: ApiMachinery) {
  if (!confirm(`Remove ${m.name}?`)) return
  try {
    await deleteMachinery(m.id)
    toast.show('Machine removed')
    openId.value = null
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The machine could not be removed.'))
  }
}
</script>

<template>
  <MachineryForm v-if="form" :parcel-id="parcelId" :machine="form.machine" :buildings="buildings.data.value ?? []" @saved="onSaved" @cancel="form = null" />
  <div v-else class="mlist">
    <p v-if="query.isPending.value" class="mute small">Loading machinery…</p>
    <p v-else-if="query.isError.value" class="err small">The machinery could not be loaded.</p>
    <template v-else>
      <div v-if="items.length" class="sum small">
        <span class="mute">{{ items.length }} {{ items.length === 1 ? 'machine' : 'machines' }} · depreciated value</span>
        <b>{{ peso(total) }}</b>
      </div>
      <p v-else class="mute small empty">No machinery recorded on this parcel yet.</p>

      <article v-for="m in items" :key="m.id" class="mach">
        <button class="top" :aria-expanded="openId === m.id" @click="openId = openId === m.id ? null : m.id">
          <span class="nm">
            <b>{{ m.name }}</b>
            <span class="mute small">{{ label('kinds', m.kind) }}<template v-if="m.building"> · in {{ m.building }}</template></span>
          </span>
          <span class="val">
            <b>{{ peso(m.valuation.value) }}</b>
            <span class="mute small">{{ m.valuation.remaining_percent }}% of {{ peso(m.valuation.original_cost) }}</span>
          </span>
        </button>
        <span v-if="m.status !== 'in_use'" class="tag small">{{ label('statuses', m.status) }}</span>

        <div v-if="openId === m.id" class="more small">
          <dl>
            <template v-if="m.brand || m.model"><dt>Brand and model</dt><dd>{{ [m.brand, m.model].filter(Boolean).join(' ') }}</dd></template>
            <template v-if="m.serial_no"><dt>Serial no.</dt><dd class="mono">{{ m.serial_no }}</dd></template>
            <template v-if="m.capacity"><dt>Capacity</dt><dd>{{ m.capacity }}</dd></template>
            <template v-if="m.date_acquired"><dt>Acquired</dt><dd>{{ date(m.date_acquired) }}</dd></template>
            <template v-if="m.date_operated"><dt>First operated</dt><dd>{{ date(m.date_operated) }}</dd></template>
            <dt>Original cost</dt>
            <dd>
              {{ peso(m.valuation.original_cost) }}
              <span v-if="m.freight_cost || m.installation_cost || m.other_cost" class="mute">
                ({{ peso(m.acquisition_cost) }} + {{ peso(m.freight_cost + m.installation_cost + m.other_cost) }} freight, installation and other)
              </span>
            </dd>
            <template v-if="m.useful_life_years"><dt>Useful life</dt><dd>{{ m.useful_life_years }} years</dd></template>
            <template v-if="m.condition"><dt>Condition</dt><dd>{{ label('conditions', m.condition) }}</dd></template>
            <template v-if="m.remarks"><dt>Remarks</dt><dd class="rem">{{ m.remarks }}</dd></template>
          </dl>

          <div class="dep">
            <b>Depreciation</b>
            <p v-if="!m.date_operated && !m.date_acquired" class="mute">Add when it was acquired or first operated to depreciate it. Until then it is valued at its original cost.</p>
            <p v-else>
              {{ m.valuation.years_used }} {{ m.valuation.years_used === 1 ? 'year' : 'years' }} of use × {{ m.valuation.rate }}% a year = {{ m.valuation.depreciation_percent }}%
              <template v-if="m.valuation.floor_reached">, held at the {{ m.valuation.floor }}% minimum value</template>.
              Value as of {{ date(m.valuation.as_of) }}: <b>{{ peso(m.valuation.value) }}</b>.
            </p>
            <table v-if="detail.data.value?.id === m.id && detail.data.value.schedule?.length" class="sched">
              <thead><tr><th>Year</th><th>Years of use</th><th>Remaining</th><th>Value</th></tr></thead>
              <tbody>
                <tr v-for="r in detail.data.value.schedule" :key="r.year" :class="{ now: r.years_used === m.valuation.years_used }">
                  <td>{{ r.year }}</td><td>{{ r.years_used }}</td><td>{{ r.remaining_percent }}%</td><td>{{ peso(r.value) }}</td>
                </tr>
              </tbody>
            </table>
            <p class="mute">
              <template v-if="m.valuation.from_code">The Local Government Code's limits: at most {{ m.valuation.rate }}% a year, down to {{ m.valuation.floor }}% of the original cost.</template>
              <template v-else>Your LGU's rate of {{ m.valuation.rate }}% a year, down to {{ m.valuation.floor }}% of the original cost (LGU Settings → Tax rates).</template>
            </p>
          </div>

          <div v-if="canEdit" class="acts">
            <button class="btn sm" @click="form = { machine: m }">Edit</button>
            <button class="btn sm danger" @click="remove(m)">Remove</button>
          </div>
        </div>
      </article>

      <button v-if="canEdit" class="btn p add" @click="form = { machine: null }">Add machine</button>
      <p v-else-if="retired" class="mute small">Retired parcels are read-only.</p>
      <p v-if="settings && !items.length" class="mute small">Machinery is valued at its original cost less {{ settings.rate }}% a year of use, down to {{ settings.floor }}%.</p>
    </template>
  </div>
</template>

<style scoped>
.mlist { display: grid; gap: 10px; padding: 10px 0; align-content: start; }
.mlist p { margin: 0; }
.sum { display: flex; justify-content: space-between; align-items: baseline; }
.empty { padding: 8px 0; }
.mach { display: grid; gap: 6px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 8px; background: var(--card); }
.top { display: flex; justify-content: space-between; gap: 10px; padding: 0; border: 0; background: none; text-align: left; font: inherit; color: inherit; cursor: pointer; }
.nm, .val { display: grid; gap: 2px; }
.val { text-align: right; flex: none; }
.tag { justify-self: start; padding: 1px 8px; border-radius: 10px; background: #F2F4F7; color: #344054; }
.more { display: grid; gap: 10px; padding-top: 8px; border-top: 1px solid var(--line); }
dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 12px; margin: 0; }
dt { color: var(--mute); }
dd { margin: 0; }
.rem { white-space: pre-line; }
.dep { display: grid; gap: 6px; }
.sched { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
.sched th, .sched td { padding: 3px 6px; border-bottom: 1px solid var(--line); text-align: right; }
.sched th:first-child, .sched td:first-child { text-align: left; }
.sched tr.now td { font-weight: 700; background: #F5F8FF; }
.acts { display: flex; gap: 6px; }
.btn.sm { padding: 4px 10px; font-size: 12px; }
.danger { color: #B42318; border-color: #FDA29B; }
.err { color: var(--red); }
.add { justify-self: start; }
</style>
