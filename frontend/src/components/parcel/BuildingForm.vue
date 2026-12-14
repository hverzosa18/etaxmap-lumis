<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useQuery } from '@tanstack/vue-query'
import { errorMessage } from '@/lib/api'
import { createBuilding, fetchBuildingOptions, updateBuilding, type ApiBuilding, type BuildingFields } from '@/lib/buildings'
import { useToastStore } from '@/stores/toast'

/** Adding a building to a parcel, or correcting one (plan Day 57). Its shape is drawn on the map. */
const props = defineProps<{ parcelId: number; building?: ApiBuilding | null }>()
const emit = defineEmits<{ saved: [building: ApiBuilding]; cancel: [] }>()
const toast = useToastStore()
const options = useQuery({ queryKey: ['building-options'], queryFn: fetchBuildingOptions, staleTime: Infinity })

const b = props.building
const form = reactive({
  label: b?.label ?? '',
  kind: b?.kind ?? 'residential',
  floors: b?.floors ?? null,
  floor_area_sqm: b?.floor_area_sqm ?? null,
  year_built: b?.year_built ?? null,
  structure: b?.structure ?? '',
  condition: b?.condition ?? '',
  remarks: b?.remarks ?? '',
})
const errors = ref<Record<string, string>>({})
const error = ref('')
const saving = ref(false)
const thisYear = new Date().getFullYear()

const blankToNull = (v: string | number | null) => (v === '' || v === null ? null : v)

async function save() {
  saving.value = true
  error.value = ''
  errors.value = {}
  const fields: BuildingFields = {
    label: (blankToNull(form.label.trim()) as string | null),
    kind: form.kind,
    floors: blankToNull(form.floors) as number | null,
    floor_area_sqm: blankToNull(form.floor_area_sqm) as number | null,
    year_built: blankToNull(form.year_built) as number | null,
    structure: blankToNull(form.structure) as string | null,
    condition: blankToNull(form.condition) as string | null,
    remarks: blankToNull(form.remarks.trim()) as string | null,
  }
  try {
    const saved = b ? await updateBuilding(b.id, b.version, fields) : await createBuilding(props.parcelId, fields)
    toast.show(b ? 'Building saved' : 'Building added')
    emit('saved', saved)
  } catch (e) {
    const data = (e as { response?: { data?: { errors?: Record<string, string[]> } } }).response?.data
    if (data?.errors) errors.value = Object.fromEntries(Object.entries(data.errors).map(([k, v]) => [k, v[0] ?? '']))
    error.value = errorMessage(e, 'The building could not be saved.')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <form class="bform" @submit.prevent="save">
    <b>{{ b ? 'Edit building' : 'Add a building' }}</b>
    <label class="f">
      Name <span class="mute">(optional)</span>
      <input v-model="form.label" maxlength="100" placeholder="e.g. Main house, Warehouse 2" />
    </label>
    <div class="row">
      <label class="f">
        Type
        <select v-model="form.kind" required>
          <option v-for="o in options.data.value?.kinds ?? []" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
        <span v-if="errors.kind" class="err small">{{ errors.kind }}</span>
      </label>
      <label class="f">
        Floors
        <input v-model.number="form.floors" type="number" min="1" max="200" inputmode="numeric" />
        <span v-if="errors.floors" class="err small">{{ errors.floors }}</span>
      </label>
    </div>
    <div class="row">
      <label class="f">
        Floor area (m²)
        <input v-model.number="form.floor_area_sqm" type="number" min="0" step="0.01" inputmode="decimal" />
        <span v-if="errors.floor_area_sqm" class="err small">{{ errors.floor_area_sqm }}</span>
      </label>
      <label class="f">
        Year built
        <input v-model.number="form.year_built" type="number" min="1800" :max="thisYear + 1" inputmode="numeric" />
        <span v-if="errors.year_built" class="err small">{{ errors.year_built }}</span>
      </label>
    </div>
    <div class="row">
      <label class="f">
        Structure
        <select v-model="form.structure">
          <option value="">Not recorded</option>
          <option v-for="o in options.data.value?.structures ?? []" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
      </label>
      <label class="f">
        Condition
        <select v-model="form.condition">
          <option value="">Not recorded</option>
          <option v-for="o in options.data.value?.conditions ?? []" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
      </label>
    </div>
    <label class="f">
      Remarks
      <textarea v-model="form.remarks" rows="2" maxlength="1000" />
    </label>
    <p v-if="!b" class="mute small">Draw its footprint or place it on the map after saving.</p>
    <p v-if="error" class="err small" role="alert">{{ error }}</p>
    <div class="acts">
      <button class="btn p" type="submit" :disabled="saving">{{ saving ? 'Saving…' : b ? 'Save building' : 'Add building' }}</button>
      <button class="btn" type="button" :disabled="saving" @click="emit('cancel')">Cancel</button>
    </div>
  </form>
</template>

<style scoped>
.bform { display: grid; gap: 12px; padding: 10px 0; align-content: start; }
.bform p { margin: 0; }
.row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.f { display: grid; gap: 6px; font-size: 13px; font-weight: 600; }
.f .mute { font-weight: 400; }
.f textarea { border: 1px solid var(--line); border-radius: 6px; padding: 10px 12px; background: var(--card); font: inherit; font-size: 16px; font-weight: 400; resize: vertical; }
.err { color: var(--red); font-weight: 400; }
.acts { display: flex; gap: 10px; }
.acts .btn { flex: 1; }
</style>
