<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import axios from 'axios'
import { useQueryClient } from '@tanstack/vue-query'
import type { MultiPolygon, Polygon } from 'geojson'
import SimplifyCorners from './SimplifyCorners.vue'
import type { MapTools } from '@/composables/useMapTools'
import { errorMessage, saveBarangayOutline, type BarangayOutline, type BoundaryVersion, type OutlineCheck } from '@/lib/api'
import { formatArea, polygonArea } from '@/lib/geometry'
import type { Overlaps } from '@/lib/parcels'
import { useToastStore } from '@/stores/toast'

/**
 * Correcting a barangay's outline on the Tax Map (System Admins). A barangay boundary is a
 * legal limit: the change needs a reason, overlaps with neighbours and parcels left outside are
 * shown before saving, and the outline it replaces is kept and can be brought back.
 */
const props = defineProps<{ tools: MapTools; outline: BarangayOutline; neighbours?: (Polygon | MultiPolygon)[] }>()
const emit = defineEmits<{ saved: [outline: BarangayOutline]; close: [] }>()
const toast = useToastStore()
const queryClient = useQueryClient()

const shape = computed(() => props.tools.shape.value)
const changed = computed(() => !!shape.value && (props.tools.canUndo.value || !props.outline.geometry))
const reason = ref('')
const saving = ref(false)
/** Warnings from the last save attempt; saving again confirms them. */
const check = ref<OutlineCheck | null>(null)
/** The earlier outline brought back into the editor, if any. */
const restoring = ref<BoundaryVersion | null>(null)
const shown = ref<number | null>(null)

// A new change to the shape makes earlier warnings stale.
watch(shape, () => {
  check.value = null
  props.tools.showOverlaps(null)
})

const SOURCES = { uploaded: 'the official boundary from an uploaded file', traced: 'traced from the parcels (provisional)', drawn: 'edited on the map' }
const source = computed(() => (props.outline.boundary_source ? SOURCES[props.outline.boundary_source] : 'none yet'))

async function save() {
  if (!shape.value) return
  saving.value = true
  try {
    const saved = await saveBarangayOutline(props.outline.id, {
      geometry: shape.value,
      reason: reason.value.trim() || null,
      accept_warnings: check.value !== null,
      restored: restoring.value !== null,
    })
    toast.show(`Outline of ${saved.name} saved`)
    await Promise.all(
      ['barangay-boundaries', 'lgu-outline', 'barangays', 'sections'].map((k) => queryClient.invalidateQueries({ queryKey: [k] })),
    )
    emit('saved', saved)
  } catch (e) {
    const data = axios.isAxiosError(e) && e.response?.status === 422 ? (e.response.data as { check?: OutlineCheck }) : null
    if (data?.check) {
      check.value = data.check
      props.tools.showOverlaps(overlapFeatures(data.check))
    } else toast.show(errorMessage(e, 'The outline could not be saved.'))
  } finally {
    saving.value = false
  }
}

function overlapFeatures(c: OutlineCheck): Overlaps {
  return {
    type: 'FeatureCollection',
    features: c.overlaps.map((o, i) => ({
      type: 'Feature',
      properties: { parcel_id: i, pin: o.barangay, overlap_sqm: o.overlap_sqm },
      geometry: o.geometry,
    })),
  }
}

function toggleShown(v: BoundaryVersion) {
  shown.value = shown.value === v.id ? null : v.id
  props.tools.showEarlier(shown.value === v.id ? [v.geometry] : [])
}

function restore(v: BoundaryVersion) {
  restoring.value = v
  shown.value = null
  props.tools.showEarlier([])
  props.tools.load(v.geometry)
  props.tools.frame()
  if (!reason.value) reason.value = 'Earlier outline restored'
}

const when = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : '')
const how = { drawn: 'edited on the map', uploaded: 'replaced by an upload', restored: 'replaced by an earlier outline' }
</script>

<template>
  <section class="card" aria-label="Barangay outline">
    <header>
      <b>Outline of {{ outline.name }}</b>
      <button class="x" aria-label="Close without saving" @click="emit('close')">×</button>
    </header>
    <p class="mute small">
      <template v-if="!shape">Click to place corners around the barangay, click the first corner to finish. Corners snap to parcels and to the neighbouring barangays.</template>
      <template v-else>Drag a corner to move it, drag a midpoint to add one, right-click a corner to remove it. Ctrl+Z undoes. Corners snap to parcels and neighbouring barangays.</template>
    </p>
    <p class="small">Current outline: {{ source }}.</p>
    <p v-if="outline.boundary_source === 'uploaded'" class="small warn">
      This is the official boundary. Change it only to match a corrected official boundary or a settled boundary agreement, and say why below.
    </p>
    <p v-if="shape" class="small">
      {{ formatArea(polygonArea(shape)) }}<template v-if="outline.area_ha !== null"> · was {{ outline.area_ha.toLocaleString('en-PH') }} ha</template>
    </p>
    <SimplifyCorners v-if="shape" :tools="tools" :neighbours="neighbours" />

    <label class="f">
      Reason for the change
      <input v-model="reason" maxlength="200" placeholder="e.g. Corrected along the creek per DENR survey" />
    </label>

    <div v-if="check" class="warnbox" role="alert">
      <b>Check before saving</b>
      <p v-for="o in check.overlaps" :key="o.barangay" class="small">
        Overlaps <b>{{ o.barangay }}</b> by {{ formatArea(o.overlap_sqm) }} (shown in red).
      </p>
      <p v-if="check.parcels_outside" class="small">
        {{ check.parcels_outside }} of the barangay's {{ check.parcels_outside === 1 ? 'parcel lies' : 'parcels lie' }} outside the new outline<template v-if="check.sample_pins.length">, e.g. <span class="mono">{{ check.sample_pins.slice(0, 3).join(', ') }}</span></template>.
      </p>
      <p class="small">Adjust the outline, or save it anyway.</p>
    </div>

    <div class="acts">
      <button class="btn p" :disabled="!changed || saving" @click="save">{{ saving ? 'Saving…' : check ? 'Save anyway' : 'Save outline' }}</button>
      <button class="btn" :disabled="!tools.canUndo.value" @click="tools.undo()">Undo</button>
      <button class="btn" :disabled="saving" @click="emit('close')">Cancel</button>
    </div>

    <details v-if="outline.versions.length" class="earlier">
      <summary>Earlier outlines ({{ outline.versions.length }})</summary>
      <ul>
        <li v-for="v in outline.versions" :key="v.id">
          <div class="small">
            {{ v.area_ha.toLocaleString('en-PH') }} ha, {{ v.boundary_source ?? 'outline' }} · {{ how[v.replaced_how] }} {{ when(v.replaced_at) }}<template v-if="v.replaced_by"> by {{ v.replaced_by }}</template>
            <div v-if="v.reason" class="mute">“{{ v.reason }}”</div>
          </div>
          <div class="acts">
            <button class="btn sm" @click="toggleShown(v)">{{ shown === v.id ? 'Hide' : 'Show' }}</button>
            <button class="btn sm" @click="restore(v)">Bring back</button>
          </div>
        </li>
      </ul>
    </details>
  </section>
</template>

<style scoped>
@import './card.css';
.warn { color: #93370D; }
.warnbox { display: grid; gap: 4px; padding: 8px 10px; border-radius: 6px; background: #FEF3F2; border: 1px solid #FDA29B; color: #7A271A; }
.earlier summary { cursor: pointer; font-weight: 600; color: var(--head); }
.earlier ul { list-style: none; margin: 8px 0 0; padding: 0; display: grid; gap: 8px; }
.earlier li { display: grid; gap: 4px; padding-top: 8px; border-top: 1px solid var(--line); }
.sm { padding: 2px 8px; font-size: 12px; }
</style>
