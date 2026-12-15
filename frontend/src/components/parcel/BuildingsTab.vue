<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import BuildingForm from './BuildingForm.vue'
import PhotoGallery from './PhotoGallery.vue'
import { errorMessage } from '@/lib/api'
import { formatArea } from '@/lib/geometry'
import { deleteBuilding, fetchBuildingOptions, kindColor, listBuildings, type ApiBuilding } from '@/lib/buildings'
import { useBuildingStore } from '@/stores/buildings'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

/** A parcel's buildings (plan Day 57): what they are, where they stand, and their photos. */
const props = defineProps<{ parcelId: number; retired: boolean }>()
const session = useSessionStore()
const toast = useToastStore()
const store = useBuildingStore()
const queryClient = useQueryClient()

const query = useQuery({ queryKey: computed(() => ['buildings', props.parcelId]), queryFn: () => listBuildings(props.parcelId), staleTime: 30_000 })
const options = useQuery({ queryKey: ['building-options'], queryFn: fetchBuildingOptions, staleTime: Infinity })
const buildings = computed(() => query.data.value ?? [])
const canEdit = computed(() => session.can('buildings.edit') && !props.retired)

const label = (list: 'kinds' | 'structures' | 'conditions', v: string | null) => (v ? (options.data.value?.[list].find((o) => o.value === v)?.label ?? v) : null)
const n = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 2 })
function facts(b: ApiBuilding): string[] {
  return [
    b.floors ? `${b.floors} ${b.floors === 1 ? 'floor' : 'floors'}` : null,
    b.floor_area_sqm ? `${n(b.floor_area_sqm)} m² floor area` : null,
    b.year_built ? `built ${b.year_built}` : null,
    label('structures', b.structure),
    b.condition ? `${label('conditions', b.condition)} condition` : null,
  ].filter((x): x is string => !!x)
}
const totalFloorArea = computed(() => buildings.value.reduce((s, b) => s + (b.floor_area_sqm ?? 0), 0))

const form = ref<{ building: ApiBuilding | null } | null>(null)
/** The building whose photos are shown. */
const photosOf = ref<number | null>(null)
watch(
  () => props.parcelId,
  () => {
    form.value = null
    photosOf.value = null
  },
)
watch(
  () => store.highlightId,
  (id) => {
    if (id && store.openTab === 'Buildings' && buildings.value.some((b) => b.id === id && b.photos > 0)) photosOf.value = id
  },
)

async function refresh() {
  await queryClient.invalidateQueries({ queryKey: ['buildings'] })
}
async function onSaved() {
  form.value = null
  await refresh()
}

const removing = ref<number | null>(null)
async function remove(b: ApiBuilding) {
  if (!confirm(`Remove ${b.label ?? 'this building'}? Its photos are removed with it.`)) return
  removing.value = b.id
  try {
    await deleteBuilding(b.id)
    toast.show('Building removed')
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The building could not be removed.'))
  } finally {
    removing.value = null
  }
}

// A building clicked on the map is marked and scrolled to.
const list = ref<HTMLElement | null>(null)
watch(
  [() => store.highlightId, buildings],
  async ([id]) => {
    if (!id || store.openTab !== 'Buildings') return
    await nextTick()
    list.value?.querySelector(`[data-id="${id}"]`)?.scrollIntoView({ block: 'nearest' })
  },
  { immediate: true },
)
</script>

<template>
  <BuildingForm v-if="form" :parcel-id="parcelId" :building="form.building" @saved="onSaved" @cancel="form = null" />
  <div v-else ref="list" class="blist">
    <p v-if="query.isPending.value" class="mute small">Loading buildings…</p>
    <p v-else-if="query.isError.value" class="err small">The buildings could not be loaded.</p>
    <template v-else>
      <div v-if="buildings.length" class="sum mute small">
        {{ buildings.length }} {{ buildings.length === 1 ? 'building' : 'buildings' }}<template v-if="totalFloorArea"> · {{ n(totalFloorArea) }} m² floor area</template>
      </div>
      <p v-else class="mute small empty">No buildings recorded on this parcel yet.</p>

      <article v-for="b in buildings" :key="b.id" :data-id="b.id" class="bldg" :class="{ hl: b.id === store.highlightId && store.openTab === 'Buildings' }">
        <header>
          <i class="sw" :style="{ background: kindColor(b.kind) }" />
          <b>{{ b.label ?? label('kinds', b.kind) }}</b>
          <span v-if="b.label" class="mute small">{{ label('kinds', b.kind) }}</span>
        </header>
        <p v-if="facts(b).length" class="small">{{ facts(b).join(' · ') }}</p>
        <p class="small mute">
          <template v-if="!b.geometry">Not on the map yet</template>
          <template v-else-if="b.geometry.type === 'Point'">Placed as a point</template>
          <template v-else>Footprint {{ formatArea(b.footprint_area_sqm ?? 0) }}</template>
        </p>
        <p v-for="w in b.warnings" :key="w.code" class="warn small">{{ w.message }}</p>
        <p v-if="b.remarks" class="small rem">{{ b.remarks }}</p>
        <div class="acts">
          <button class="btn sm" :aria-expanded="photosOf === b.id" @click="photosOf = photosOf === b.id ? null : b.id">Photos{{ b.photos ? ` (${b.photos})` : '' }}</button>
          <template v-if="canEdit">
          <button class="btn sm" @click="form = { building: b }">Edit</button>
          <button class="btn sm" @click="store.drawShape(b, 'footprint')">{{ b.geometry && b.geometry.type !== 'Point' ? 'Edit footprint' : 'Draw footprint' }}</button>
          <button class="btn sm" @click="store.drawShape(b, 'point')">{{ b.geometry?.type === 'Point' ? 'Move point' : 'Place point' }}</button>
          <button class="btn sm danger" :disabled="removing === b.id" @click="remove(b)">Remove</button>
          </template>
        </div>
        <PhotoGallery v-if="photosOf === b.id" class="ph" of="building" :of-id="b.id" :can-edit="canEdit" @show-on-map="store.photoAt = $event" />
      </article>

      <button v-if="canEdit" class="btn p add" @click="form = { building: null }">Add building</button>
      <p v-else-if="retired" class="mute small">Retired parcels are read-only.</p>
    </template>
  </div>
</template>

<style scoped>
.blist { display: grid; gap: 10px; padding: 10px 0; align-content: start; }
.blist p { margin: 0; }
.sum { padding-bottom: 2px; }
.empty { padding: 8px 0; }
.bldg { display: grid; gap: 4px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 8px; background: var(--card); }
.bldg.hl { border-color: var(--navy); box-shadow: 0 0 0 2px color-mix(in srgb, var(--navy) 20%, transparent); }
.bldg header { display: flex; align-items: center; gap: 8px; }
.sw { width: 12px; height: 12px; border-radius: 3px; flex: none; }
.warn { color: #B54708; background: #FFFAEB; border-radius: 4px; padding: 3px 6px; }
.rem { white-space: pre-line; }
.acts { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px; }
.btn.sm { padding: 4px 10px; font-size: 12px; }
.danger { color: #B42318; border-color: #FDA29B; }
.err { color: var(--red); }
.add { justify-self: start; }
.ph { margin-top: 6px; padding-top: 8px; border-top: 1px solid var(--line); }
</style>
