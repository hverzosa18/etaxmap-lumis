<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import OverlapList from './OverlapList.vue'
import type { MapTools } from '@/composables/useMapTools'
import { useShapeCheck } from '@/composables/useShapeCheck'
import { useBarangays } from '@/composables/useBarangays'
import { useLgu } from '@/composables/useLgu'
import { CLASSIFICATIONS, NOT_CLASSIFIED } from '@/data/reference'
import { errorMessage, fieldErrors } from '@/lib/api'
import { formatArea, formatLength, perimeter, polygonArea } from '@/lib/geometry'
import { createParcel, overlapsFrom, type ApiParcel } from '@/lib/parcels'
import { useToastStore } from '@/stores/toast'

/** A new parcel drawn on the map, saved as a draft (plan Day 31). */
const props = defineProps<{ tools: MapTools }>()
const emit = defineEmits<{ saved: [parcel: ApiParcel] }>()

const toast = useToastStore()
const queryClient = useQueryClient()
const { barangays } = useBarangays()
const { lgu } = useLgu()
const classes = computed(
  () => lgu.value?.config.classifications ?? Object.entries(CLASSIFICATIONS).map(([code, v]) => ({ code, name: v.name, color: v.color })),
)

const { result, checking } = useShapeCheck(props.tools)
const shape = computed(() => props.tools.shape.value)
const form = reactive({ barangay_id: null as number | null, lot_no: '', classification: null as string | null })
const errors = ref<Record<string, string>>({})
const saving = ref(false)
const refused = ref(false)

// Follow the barangay the shape lies in until the user picks one.
const picked = ref(false)
watch(
  () => result.value?.barangay_id,
  (id) => {
    if (!picked.value && id) form.barangay_id = id
  },
)
watch(shape, () => (refused.value = false))
const detected = computed(() => barangays.value.find((b) => b.id === result.value?.barangay_id)?.name)
const overlaps = computed(() => result.value?.overlaps)

async function save(acceptOverlaps = false) {
  if (!shape.value) return
  saving.value = true
  errors.value = {}
  try {
    const parcel = await createParcel({
      geometry: shape.value,
      barangay_id: form.barangay_id,
      lot_no: form.lot_no.trim() || null,
      classification: form.classification,
      accept_overlaps: acceptOverlaps,
    })
    toast.show('Draft parcel saved')
    await queryClient.invalidateQueries({ queryKey: ['parcels'] })
    emit('saved', parcel)
  } catch (e) {
    const found = overlapsFrom(e)
    if (found) {
      props.tools.showOverlaps(found)
      result.value = result.value ? { ...result.value, overlaps: found } : null
      refused.value = true
    } else if ((e as { response?: { status?: number } }).response?.status === 422) errors.value = fieldErrors(e)
    else toast.show(errorMessage(e, 'The parcel could not be saved. Try again.'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="card" aria-label="New parcel">
    <header><b>New parcel</b><button class="x" aria-label="Discard drawing" @click="tools.stop()">×</button></header>
    <p v-if="!shape" class="mute small">
      Click on the map to place each corner. Click the first corner to finish. Corners snap to neighbouring parcels while
      snapping is on. Esc cancels.
    </p>
    <template v-else>
      <p class="mute small">
        {{ formatArea(polygonArea(shape)) }} · perimeter {{ formatLength(perimeter(shape)) }}. Drag corners to adjust, right-click a
        corner to remove it.
      </p>
      <label class="f">Barangay
        <select v-model="form.barangay_id" :aria-invalid="!!errors.barangay_id" @change="picked = true">
          <option :value="null" disabled>{{ checking ? 'Finding the barangay…' : 'Choose the barangay' }}</option>
          <option v-for="b in barangays" :key="b.id" :value="b.id">{{ b.name }}{{ b.id === result?.barangay_id ? ' (from the map)' : '' }}</option>
        </select>
        <small v-if="errors.barangay_id" class="err">{{ errors.barangay_id }}</small>
        <small v-else-if="!detected && !checking && result" class="mute">The shape is not inside a barangay outline.</small>
      </label>
      <div class="two">
        <label class="f">Lot no. <input v-model="form.lot_no" maxlength="50" /></label>
        <label class="f">Class
          <select v-model="form.classification">
            <option :value="null">{{ NOT_CLASSIFIED }}</option>
            <option v-for="c in classes" :key="c.code" :value="c.code">{{ c.name }} ({{ c.code }})</option>
          </select>
        </label>
      </div>
      <OverlapList :overlaps="overlaps" :checking="checking" :tolerance-sqm="result?.tolerance_sqm" />
      <small v-if="errors.geometry && !refused" class="err">{{ errors.geometry }}</small>
      <div class="acts">
        <button class="btn p" :disabled="saving" @click="save(false)">{{ saving ? 'Saving…' : 'Save as draft' }}</button>
        <button v-if="refused" class="btn" :disabled="saving" @click="save(true)">Save anyway</button>
        <button class="btn" :disabled="saving" @click="tools.startDraw()">Start over</button>
      </div>
      <p class="mute small">A PIN is given later, in PIN assignment. The parcel starts as a Draft.</p>
    </template>
  </section>
</template>

<style scoped>
@import './card.css';
</style>
