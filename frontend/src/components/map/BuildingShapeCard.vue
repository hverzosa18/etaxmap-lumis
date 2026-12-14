<script setup lang="ts">
import { computed, ref } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import SimplifyCorners from './SimplifyCorners.vue'
import type { MapTools } from '@/composables/useMapTools'
import { errorMessage } from '@/lib/api'
import { formatArea, polygonArea } from '@/lib/geometry'
import { updateBuilding, type ApiBuilding } from '@/lib/buildings'
import { useToastStore } from '@/stores/toast'

/** Drawing a building's footprint or placing it as a point (plan Day 58). */
const props = defineProps<{ tools: MapTools; building: ApiBuilding; kind: 'footprint' | 'point' }>()
const emit = defineEmits<{ saved: [building: ApiBuilding]; close: [] }>()
const toast = useToastStore()
const queryClient = useQueryClient()

const shape = computed(() => (props.kind === 'point' ? props.tools.point.value : props.tools.shape.value))
const had = props.kind === 'point' ? props.building.geometry?.type === 'Point' : !!props.building.geometry && props.building.geometry.type !== 'Point'
const original = JSON.stringify(props.building.geometry)
const changed = computed(() => !!shape.value && JSON.stringify(shape.value) !== original)
const name = props.building.label ?? 'the building'
const saving = ref(false)

async function save(geometry: typeof shape.value) {
  saving.value = true
  try {
    const b = await updateBuilding(props.building.id, props.building.version, { geometry })
    toast.show(geometry ? (b.warnings[0]?.message ?? 'Building saved on the map') : 'Building taken off the map')
    await queryClient.invalidateQueries({ queryKey: ['buildings'] })
    emit('saved', b)
  } catch (e) {
    toast.show(errorMessage(e, 'The building could not be saved.'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="card" aria-label="Building on the map">
    <header>
      <b>{{ kind === 'point' ? 'Place' : 'Footprint of' }} {{ name }}</b>
      <button class="x" aria-label="Close without saving" @click="emit('close')">×</button>
    </header>
    <p class="mute small">
      <template v-if="kind === 'point' && !shape">Click where the building stands.</template>
      <template v-else-if="kind === 'point'">Drag the point to move it.</template>
      <template v-else-if="!shape">Click to place the building's corners, click the first corner to finish. Corners snap to the parcel's edges.</template>
      <template v-else>Drag a corner to move it, drag a midpoint to add one, right-click a corner to remove it. Ctrl+Z undoes.</template>
    </p>
    <p v-if="kind === 'footprint' && shape && shape.type !== 'Point'" class="small">{{ formatArea(polygonArea(shape)) }}</p>
    <p v-if="kind === 'point' && building.geometry && building.geometry.type !== 'Point'" class="small">Saving a point replaces its footprint.</p>
    <p v-if="kind === 'footprint' && building.geometry?.type === 'Point'" class="small">Saving a footprint replaces its point.</p>
    <SimplifyCorners v-if="kind === 'footprint' && shape" :tools="tools" />
    <div class="acts">
      <button class="btn p" :disabled="!changed || saving" @click="save(shape)">{{ saving ? 'Saving…' : 'Save' }}</button>
      <button v-if="kind === 'footprint'" class="btn" :disabled="!tools.canUndo.value" @click="tools.undo()">Undo</button>
      <button v-if="had" class="btn" :disabled="saving" title="Keep the building but take it off the map" @click="save(null)">Remove from map</button>
      <button class="btn" :disabled="saving" @click="emit('close')">Cancel</button>
    </div>
  </section>
</template>

<style scoped>
@import './card.css';
</style>
