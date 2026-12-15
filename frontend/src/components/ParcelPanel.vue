<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { RouterLink } from 'vue-router'
import StatusBadge from '@/components/StatusBadge.vue'
import ParcelInfo from '@/components/parcel/ParcelInfo.vue'
import ParcelEditForm from '@/components/parcel/ParcelEditForm.vue'
import ParcelHistory from '@/components/parcel/ParcelHistory.vue'
import PlannedTab from '@/components/parcel/PlannedTab.vue'
import BuildingsTab from '@/components/parcel/BuildingsTab.vue'
import PhotoGallery from '@/components/parcel/PhotoGallery.vue'
import MachineryTab from '@/components/parcel/MachineryTab.vue'
import BusinessesTab from '@/components/parcel/BusinessesTab.vue'
import DocumentsTab from '@/components/parcel/DocumentsTab.vue'
import RetireParcelForm from '@/components/parcel/RetireParcelForm.vue'
import { CLASSIFICATIONS, NOT_CLASSIFIED } from '@/data/reference'
import { errorMessage } from '@/lib/api'
import { assessLabel, fetchParcel, overlapsFrom, restoreParcel, taxLabel, type ApiParcel } from '@/lib/parcels'
import { assessTone, taxTone } from '@/lib/status'
import { useLgu } from '@/composables/useLgu'
import { useBuildingStore } from '@/stores/buildings'
import { useParcelStore } from '@/stores/parcels'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

/** The right-hand panel of the tax map: the selected parcel (plan Days 22–23). */
const props = defineProps<{ parcelId: number | null }>()
const emit = defineEmits<{ saved: [parcel: ApiParcel] }>()
const session = useSessionStore()
const { lgu } = useLgu()

const id = computed(() => props.parcelId)
const query = useQuery({
  queryKey: computed(() => ['parcel', id.value]),
  queryFn: () => fetchParcel(id.value!),
  enabled: computed(() => id.value !== null),
  staleTime: 30_000,
})
const parcel = computed(() => (id.value === null ? null : (query.data.value ?? null)))

const TABS = ['Info', 'Buildings', 'Machinery', 'Businesses', 'History', 'FAAS/TD', 'Documents'] as const
type Tab = (typeof TABS)[number]
const PLANNED: Record<Exclude<Tab, 'Info' | 'History' | 'Buildings' | 'Machinery' | 'Businesses' | 'Documents'>, string> = {
  'FAAS/TD': 'FAAS and Tax Declarations arrive in Phase 5, computed from your approved SMV schedule.',
}
const buildingStore = useBuildingStore()
// A building clicked on the map opens its parcel on the Buildings tab.
const firstTab = (): Tab => (id.value !== null && buildingStore.openTabFor === id.value ? buildingStore.openTab : 'Info')
const tab = ref<Tab>(firstTab())
const editing = ref(false)
const retiring = ref(false)
watch(
  () => buildingStore.opened,
  () => {
    if (buildingStore.openTabFor !== id.value || editing.value || retiring.value) return
    tab.value = buildingStore.openTab
  },
)
watch(id, () => {
  if (buildingStore.openTabFor !== id.value) buildingStore.highlightId = null
  tab.value = firstTab()
  editing.value = false
  retiring.value = false
})

const className = computed(() => {
  const code = parcel.value?.classification ?? null
  if (code === null) return NOT_CLASSIFIED
  return lgu.value?.config.classifications.find((c) => c.code === code)?.name ?? CLASSIFICATIONS[code as keyof typeof CLASSIFICATIONS]?.name ?? code
})
const retired = computed(() => !!parcel.value?.retired_at)
const canEdit = computed(() => session.can('parcels.edit') && !retired.value)
const canAssign = computed(() => session.can('pins.assign') && !retired.value)
const store = useParcelStore()
const kindLabel = (k: string | null) => (k === 'merge' ? 'merge' : 'split')
const date = (iso: string) => new Date(iso).toLocaleDateString(undefined, { dateStyle: 'medium' })

function onSaved(p: ApiParcel) {
  editing.value = false
  emit('saved', p)
}

// Retiring a parcel on its own, and undoing it (Assessors).
const toast = useToastStore()
const queryClient = useQueryClient()
/** Retired on its own, not replaced by a split or merge. */
const retiredAlone = computed(() => retired.value && !parcel.value?.children?.length)
const canRetire = computed(() => session.can('parcels.retire') && !retired.value)
const canRestore = computed(() => session.can('parcels.retire') && retiredAlone.value)
const restoring = ref(false)

async function afterChange(p: ApiParcel) {
  queryClient.setQueryData(['parcel', p.id], p)
  await queryClient.invalidateQueries({ queryKey: ['pins', 'retired'] })
  emit('saved', p)
}

function onRetired(p: ApiParcel) {
  retiring.value = false
  afterChange(p)
}

async function restore() {
  const p = parcel.value
  if (!p || !window.confirm(`Restore ${p.pin ?? 'this parcel'}? It goes back on the map and can be edited again.`)) return
  restoring.value = true
  try {
    let restored: ApiParcel
    try {
      restored = await restoreParcel(p.id, p.version)
    } catch (e) {
      if (!overlapsFrom(e) || !window.confirm(`${errorMessage(e)}\n\nRestore it anyway?`)) throw e
      restored = await restoreParcel(p.id, p.version, true)
    }
    toast.show(`${restored.pin ?? 'Parcel'} restored`)
    await afterChange(restored)
  } catch (e) {
    if (!overlapsFrom(e)) toast.show(errorMessage(e, 'The parcel could not be restored.'))
  } finally {
    restoring.value = false
  }
}
</script>

<template>
  <aside class="rp" aria-label="Parcel details">
    <div v-if="parcelId === null" class="empty">Select a parcel on the map</div>
    <div v-else-if="query.isError.value" class="empty">
      <b class="ink">This parcel could not be loaded</b>
      <span>{{ errorMessage(query.error.value) }}</span>
      <button class="btn" @click="query.refetch()">Try again</button>
    </div>
    <div v-else-if="!parcel" class="empty" aria-busy="true">Loading parcel…</div>
    <template v-else>
      <div class="ph">
        <div class="row">
          <span class="sec">PARCEL DETAILS</span>
          <span class="mute small right">{{ parcel.lot_no ? `Lot ${parcel.lot_no}` : '' }}</span>
        </div>
        <div class="pin">{{ parcel.pin ?? 'No PIN · Draft' }}</div>
        <div class="badges">
          <StatusBadge :tone="assessTone[assessLabel(parcel.assessment_status)]">{{ assessLabel(parcel.assessment_status) }}</StatusBadge>
          <StatusBadge v-if="parcel.tax_status" :tone="taxTone[taxLabel(parcel.tax_status)]">Tax {{ taxLabel(parcel.tax_status).toLowerCase() }}</StatusBadge>
          <StatusBadge>{{ className }}</StatusBadge>
          <StatusBadge v-if="parcel.warnings.length" tone="warn">Check area</StatusBadge>
          <StatusBadge v-if="retired" tone="bad">Retired</StatusBadge>
        </div>
        <div v-if="retiredAlone" class="lineage retired" role="note">
          Retired on {{ date(parcel.retired_at!) }}<template v-if="parcel.retired_by"> by {{ parcel.retired_by }}</template>: {{ parcel.retired_reason ?? 'no reason given' }}.
          Kept for the record with its PIN; it cannot be edited.
        </div>
        <div v-else-if="retired" class="lineage retired" role="note">
          Replaced on {{ date(parcel.retired_at!) }} by a {{ kindLabel(parcel.children?.[0]?.kind ?? null) }}. Kept for the record; it cannot be edited.
          <span v-if="parcel.children?.length" class="links">
            New:
            <button v-for="c in parcel.children" :key="c.id" class="lk mono" @click="store.focus(c.id)">{{ c.pin ?? `draft #${c.id}` }}</button>
          </span>
        </div>
        <div v-if="parcel.parents?.length" class="lineage">
          From a {{ kindLabel(parcel.parents[0]!.kind) }} of
          <button v-for="p in parcel.parents" :key="p.id" class="lk mono" @click="store.focus(p.id)">{{ p.pin ?? `draft #${p.id}` }}</button>
        </div>
      </div>

      <ParcelEditForm v-if="editing" :parcel="parcel" @saved="onSaved" @cancel="editing = false" />
      <RetireParcelForm v-else-if="retiring" :parcel="parcel" @retired="onRetired" @cancel="retiring = false" />
      <template v-else>
        <div class="ptabs scroll" role="tablist">
          <button v-for="t in TABS" :key="t" role="tab" :aria-selected="t === tab" :class="{ on: t === tab }" @click="tab = t">{{ t }}</button>
        </div>

        <div class="pbody" role="tabpanel">
          <template v-if="tab === 'Info'">
            <ParcelInfo :parcel="parcel" :class-name="className" />
            <PhotoGallery class="pphotos" of="parcel" :of-id="parcel.id" :can-edit="canEdit" title="Parcel photos" @show-on-map="buildingStore.photoAt = $event" />
          </template>
          <ParcelHistory v-else-if="tab === 'History'" :parcel-id="parcel.id" />
          <BuildingsTab v-else-if="tab === 'Buildings'" :parcel-id="parcel.id" :retired="retired" />
          <MachineryTab v-else-if="tab === 'Machinery'" :parcel-id="parcel.id" :retired="retired" />
          <BusinessesTab v-else-if="tab === 'Businesses'" :parcel-id="parcel.id" :retired="retired" />
          <DocumentsTab v-else-if="tab === 'Documents'" :parcel-id="parcel.id" :retired="retired" />
          <PlannedTab v-else :title="tab" :when="PLANNED[tab]" />
        </div>

        <div class="pfoot">
          <RouterLink v-if="!parcel.pin && canAssign" class="btn g" to="/pin-assignment">Assign PIN</RouterLink>
          <button v-if="canEdit" class="btn p" @click="editing = true">Edit parcel</button>
          <button v-if="canRetire" class="btn danger" @click="retiring = true">Retire</button>
          <button v-if="canRestore" class="btn" :disabled="restoring" @click="restore">{{ restoring ? 'Restoring…' : 'Restore parcel' }}</button>
          <span v-else-if="retired" class="mute small">Retired parcels are read-only.</span>
          <span v-else class="mute small">You can view this parcel. Editing needs the Encoder, Tax Mapper or Assessor role.</span>
        </div>
      </template>
    </template>
  </aside>
</template>

<style scoped>
.pphotos { margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--line); }
.danger { color: #B42318; border-color: #FDA29B; }
.rp { background: var(--card); overflow: auto; border-left: 1px solid var(--line); display: flex; flex-direction: column; }
.ph { padding: 18px 20px 12px; display: grid; gap: 8px; border-bottom: 1px solid var(--line); }
.row { display: flex; align-items: center; }
.right { margin-left: auto; }
.pin { font: 500 21px var(--mono); color: var(--head); }
.lineage { font-size: 12px; line-height: 1.5; color: var(--head); }
.lineage.retired { background: var(--redBg); color: var(--red); padding: 8px 10px; border-radius: 6px; }
.links { display: block; }
.lk { border: 0; background: none; padding: 0 4px; color: var(--blue); text-decoration: underline; cursor: pointer; font-size: 12px; }
.badges { display: flex; gap: 6px; flex-wrap: wrap; }
.ptabs { display: flex; padding: 0 10px; border-bottom: 1px solid var(--line); }
.ptabs button {
  border: 0;
  background: none;
  padding: 11px 8px;
  font-size: 12px;
  font-weight: 600;
  color: var(--mute);
  border-bottom: 2px solid transparent;
  cursor: pointer;
  white-space: nowrap;
}
.ptabs button.on { color: var(--head); border-bottom-color: var(--navy); }
.pbody { padding: 6px 20px 16px; flex: 1; overflow: auto; }
.pfoot { display: flex; gap: 10px; padding: 14px 20px; border-top: 1px solid var(--line); align-items: center; }
.pfoot .btn { flex: 1; }
.ink { color: var(--ink); }
@media (max-width: 1100px) { .rp { border: 0; border-top: 1px solid var(--line); } }
</style>
