<script setup lang="ts">
import { computed, ref } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import type { MultiPolygon, Polygon } from 'geojson'
import SimplifyCorners from './SimplifyCorners.vue'
import type { MapTools } from '@/composables/useMapTools'
import { errorMessage } from '@/lib/api'
import { formatArea, polygonArea } from '@/lib/geometry'
import { updateSection, type ApiSection } from '@/lib/parcels'
import { useToastStore } from '@/stores/toast'

/** Drawing or correcting a tax map section's outline (plan Day 39). */
const props = defineProps<{ tools: MapTools; section: ApiSection; neighbours?: (Polygon | MultiPolygon)[] }>()
const emit = defineEmits<{ saved: [section: ApiSection]; close: [] }>()
const toast = useToastStore()
const queryClient = useQueryClient()

const shape = computed(() => props.tools.shape.value)
const changed = computed(() => !!shape.value && (props.tools.canUndo.value || !props.section.geometry))
const saving = ref(false)

async function save() {
  if (!shape.value) return
  saving.value = true
  try {
    const s = await updateSection(props.section.id, { geometry: shape.value })
    toast.show(`Outline of section ${s.number} saved`)
    await queryClient.invalidateQueries({ queryKey: ['sections'] })
    emit('saved', s)
  } catch (e) {
    toast.show(errorMessage(e, 'The outline could not be saved.'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="card" aria-label="Section outline">
    <header>
      <b>Section {{ String(section.number).padStart(2, '0') }} · {{ section.barangay }}</b>
      <button class="x" aria-label="Close without saving" @click="emit('close')">×</button>
    </header>
    <p class="mute small">
      <template v-if="!shape">Click to place corners around the section, click the first corner to finish. Corners snap to parcels.</template>
      <template v-else>Drag a corner to move it, drag a midpoint to add one, right-click a corner to remove it. Ctrl+Z undoes.</template>
    </p>
    <p v-if="section.boundary_source === 'traced'" class="small">This outline was traced from parcels. Saving makes it a drawn outline, kept when sections are traced again.</p>
    <p v-if="shape" class="small">{{ formatArea(polygonArea(shape)) }}</p>
    <SimplifyCorners v-if="shape" :tools="tools" :neighbours="neighbours" />
    <div class="acts">
      <button class="btn p" :disabled="!changed || saving" @click="save">{{ saving ? 'Saving…' : 'Save outline' }}</button>
      <button class="btn" :disabled="!tools.canUndo.value" @click="tools.undo()">Undo</button>
      <button class="btn" :disabled="saving" @click="emit('close')">Cancel</button>
    </div>
  </section>
</template>

<style scoped>
@import './card.css';
</style>
