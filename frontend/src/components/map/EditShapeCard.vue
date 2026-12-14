<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import type { MultiPolygon, Polygon } from 'geojson'
import OverlapList from './OverlapList.vue'
import SimplifyCorners from './SimplifyCorners.vue'
import type { MapTools } from '@/composables/useMapTools'
import { useShapeCheck } from '@/composables/useShapeCheck'
import { errorMessage } from '@/lib/api'
import { formatArea, formatLength, perimeter, polygonArea } from '@/lib/geometry'
import { deleteParcel, fetchShapeVersions, overlapsFrom, updateParcel, type ApiParcel } from '@/lib/parcels'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

/** Changing a parcel's shape (plan Day 32): corners, moving, undo, earlier shapes, delete a draft. */
const props = defineProps<{ tools: MapTools; parcel: ApiParcel; neighbours?: (Polygon | MultiPolygon)[] }>()
const emit = defineEmits<{ saved: [parcel: ApiParcel]; deleted: [id: number] }>()

const toast = useToastStore()
const session = useSessionStore()
const queryClient = useQueryClient()
const { result, checking } = useShapeCheck(props.tools, () => props.parcel.id)
const shape = computed(() => props.tools.shape.value)
const changed = computed(() => props.tools.canUndo.value)
const saving = ref(false)
const refused = ref(false)
watch(shape, () => (refused.value = false))

// Measured the same way as the live figure, so an unchanged shape reads the same.
const before = computed(() => (props.parcel.geometry ? polygonArea(props.parcel.geometry) : null))
const now = computed(() => (shape.value ? polygonArea(shape.value) : null))

// Earlier shapes, drawn dashed when asked for.
const versions = useQuery({ queryKey: computed(() => ['parcel', props.parcel.id, 'shapes']), queryFn: () => fetchShapeVersions(props.parcel.id) })
const showEarlier = ref(false)
watch([showEarlier, () => versions.data.value], ([on, list]) => props.tools.showEarlier(on && list ? list.map((v) => v.geometry) : []))

const canDelete = computed(() => session.can('parcels.geometry.edit') && props.parcel.assessment_status === 'draft')

async function save(acceptOverlaps = false) {
  if (!shape.value) return
  saving.value = true
  try {
    const parcel = await updateParcel(props.parcel.id, props.parcel.version, { geometry: shape.value, accept_overlaps: acceptOverlaps })
    toast.show('Shape saved')
    await queryClient.invalidateQueries({ queryKey: ['parcel', props.parcel.id] })
    emit('saved', parcel)
  } catch (e) {
    const found = overlapsFrom(e)
    if (found) {
      props.tools.showOverlaps(found)
      result.value = result.value ? { ...result.value, overlaps: found } : null
      refused.value = true
    } else toast.show(errorMessage(e, 'The shape could not be saved. Try again.'))
  } finally {
    saving.value = false
  }
}

async function remove() {
  const name = props.parcel.pin ?? `draft parcel #${props.parcel.id}`
  if (!window.confirm(`Delete ${name}? This removes the parcel and its shape for good.`)) return
  try {
    await deleteParcel(props.parcel.id)
    toast.show('Parcel deleted')
    await queryClient.invalidateQueries({ queryKey: ['parcels'] })
    emit('deleted', props.parcel.id)
  } catch (e) {
    toast.show(errorMessage(e, 'The parcel could not be deleted.'))
  }
}
</script>

<template>
  <section class="card" aria-label="Edit shape">
    <header>
      <b>Edit shape · <span class="mono">{{ parcel.pin ?? 'Draft, no PIN' }}</span></b>
      <button class="x" aria-label="Stop editing without saving" @click="tools.stop()">×</button>
    </header>
    <p class="mute small">
      <template v-if="tools.moving.value">Drag the shape to move it.</template>
      <template v-else>Drag a corner to move it, drag a midpoint to add a corner, right-click a corner to remove it.</template>
      Ctrl+Z undoes, Esc stops without saving.
    </p>
    <p v-if="shape" class="small">
      {{ now !== null ? formatArea(now) : '' }}<template v-if="before !== null && changed"> (was {{ formatArea(before) }})</template>
      · perimeter {{ formatLength(perimeter(shape)) }}
    </p>
    <SimplifyCorners v-if="shape && !tools.moving.value" :tools="tools" :neighbours="neighbours" />
    <div class="acts">
      <button class="btn" :aria-pressed="tools.moving.value" @click="tools.toggleMove()">{{ tools.moving.value ? 'Edit corners' : 'Move shape' }}</button>
      <button class="btn" :disabled="!changed" @click="tools.undo()">Undo</button>
      <button class="btn" @click="tools.frame()">Zoom to shape</button>
    </div>
    <OverlapList :overlaps="result?.overlaps" :checking="checking" :tolerance-sqm="result?.tolerance_sqm" />
    <div class="acts">
      <button class="btn p" :disabled="!changed || saving" @click="save(false)">{{ saving ? 'Saving…' : 'Save shape' }}</button>
      <button v-if="refused" class="btn" :disabled="saving" @click="save(true)">Save anyway</button>
      <button class="btn" :disabled="saving" @click="tools.stop()">Cancel</button>
      <button v-if="canDelete" class="btn danger" :disabled="saving" @click="remove">Delete parcel</button>
    </div>
    <label v-if="versions.data.value?.length" class="row small">
      <input v-model="showEarlier" type="checkbox" />
      Show {{ versions.data.value.length }} earlier {{ versions.data.value.length === 1 ? 'shape' : 'shapes' }} (dashed grey)
    </label>
  </section>
</template>

<style scoped>
@import './card.css';
</style>
