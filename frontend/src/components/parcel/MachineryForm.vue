<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useQuery } from '@tanstack/vue-query'
import { errorMessage } from '@/lib/api'
import type { ApiBuilding } from '@/lib/buildings'
import { createMachinery, fetchMachineryOptions, peso, updateMachinery, type ApiMachinery, type MachineryFields } from '@/lib/machinery'
import { useToastStore } from '@/stores/toast'

/** Adding a machine to a parcel, or correcting one (plan Day 63). */
const props = defineProps<{ parcelId: number; machine?: ApiMachinery | null; buildings: ApiBuilding[] }>()
const emit = defineEmits<{ saved: [machine: ApiMachinery]; cancel: [] }>()
const toast = useToastStore()
const options = useQuery({ queryKey: ['machinery-options'], queryFn: fetchMachineryOptions, staleTime: Infinity })

const m = props.machine
const form = reactive({
  name: m?.name ?? '',
  kind: m?.kind ?? 'production',
  building_id: m?.building_id ?? null,
  brand: m?.brand ?? '',
  model: m?.model ?? '',
  serial_no: m?.serial_no ?? '',
  capacity: m?.capacity ?? '',
  date_acquired: m?.date_acquired ?? '',
  date_operated: m?.date_operated ?? '',
  acquisition_cost: m?.acquisition_cost ?? null,
  freight_cost: m?.freight_cost || null,
  installation_cost: m?.installation_cost || null,
  other_cost: m?.other_cost || null,
  useful_life_years: m?.useful_life_years ?? null,
  condition: m?.condition ?? '',
  status: m?.status ?? 'in_use',
  remarks: m?.remarks ?? '',
})
const original = computed(() => [form.acquisition_cost, form.freight_cost, form.installation_cost, form.other_cost].reduce<number>((s, v) => s + (Number(v) || 0), 0))
const today = new Date().toISOString().slice(0, 10)
const errors = ref<Record<string, string>>({})
const error = ref('')
const saving = ref(false)

const text = (v: string) => (v.trim() === '' ? null : v.trim())
const num = (v: number | string | null) => (v === '' || v === null ? null : Number(v))

async function save() {
  saving.value = true
  error.value = ''
  errors.value = {}
  const fields: MachineryFields = {
    name: form.name.trim(),
    kind: form.kind,
    building_id: form.building_id,
    brand: text(form.brand),
    model: text(form.model),
    serial_no: text(form.serial_no),
    capacity: text(form.capacity),
    date_acquired: text(form.date_acquired),
    date_operated: text(form.date_operated),
    acquisition_cost: num(form.acquisition_cost) as number,
    freight_cost: num(form.freight_cost) ?? 0,
    installation_cost: num(form.installation_cost) ?? 0,
    other_cost: num(form.other_cost) ?? 0,
    useful_life_years: num(form.useful_life_years),
    condition: text(form.condition),
    status: form.status,
    remarks: text(form.remarks),
  }
  try {
    const saved = m ? await updateMachinery(m.id, m.version, fields) : await createMachinery(props.parcelId, fields)
    toast.show(m ? 'Machine saved' : 'Machine added')
    emit('saved', saved)
  } catch (e) {
    const data = (e as { response?: { data?: { errors?: Record<string, string[]> } } }).response?.data
    if (data?.errors) errors.value = Object.fromEntries(Object.entries(data.errors).map(([k, v]) => [k, v[0] ?? '']))
    error.value = errorMessage(e, 'The machine could not be saved.')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <form class="mform" @submit.prevent="save">
    <b>{{ m ? 'Edit machine' : 'Add a machine' }}</b>
    <label class="f">
      Name
      <input v-model="form.name" maxlength="150" required placeholder="e.g. Diesel generator, Rice mill" :aria-invalid="!!errors.name" />
      <small v-if="errors.name" class="err">{{ errors.name }}</small>
    </label>
    <div class="row">
      <label class="f">
        Type
        <select v-model="form.kind" required>
          <option v-for="o in options.data.value?.kinds ?? []" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
      </label>
      <label class="f">
        In building
        <select v-model="form.building_id" :aria-invalid="!!errors.building_id">
          <option :value="null">Not in a building</option>
          <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.label ?? `Building #${b.id}` }}</option>
        </select>
        <small v-if="errors.building_id" class="err">{{ errors.building_id }}</small>
      </label>
    </div>
    <div class="row">
      <label class="f">Brand<input v-model="form.brand" maxlength="100" /></label>
      <label class="f">Model<input v-model="form.model" maxlength="100" /></label>
    </div>
    <div class="row">
      <label class="f">Serial no.<input v-model="form.serial_no" maxlength="100" /></label>
      <label class="f">Capacity<input v-model="form.capacity" maxlength="100" placeholder="e.g. 500 kVA" /></label>
    </div>
    <div class="row">
      <label class="f">
        Date acquired
        <input v-model="form.date_acquired" type="date" :max="today" :aria-invalid="!!errors.date_acquired" />
        <small v-if="errors.date_acquired" class="err">{{ errors.date_acquired }}</small>
      </label>
      <label class="f">
        Date first operated
        <input v-model="form.date_operated" type="date" :max="today" :aria-invalid="!!errors.date_operated" />
        <small v-if="errors.date_operated" class="err">{{ errors.date_operated }}</small>
      </label>
    </div>
    <div class="row">
      <label class="f">
        Acquisition cost (₱)
        <input v-model.number="form.acquisition_cost" type="number" min="0" step="0.01" required inputmode="decimal" :aria-invalid="!!errors.acquisition_cost" />
        <small v-if="errors.acquisition_cost" class="err">{{ errors.acquisition_cost }}</small>
      </label>
      <label class="f">Freight (₱)<input v-model.number="form.freight_cost" type="number" min="0" step="0.01" inputmode="decimal" /></label>
    </div>
    <div class="row">
      <label class="f">Installation (₱)<input v-model.number="form.installation_cost" type="number" min="0" step="0.01" inputmode="decimal" /></label>
      <label class="f">Other costs (₱)<input v-model.number="form.other_cost" type="number" min="0" step="0.01" inputmode="decimal" /></label>
    </div>
    <p class="mute small">Original cost {{ peso(original) }}: acquisition with freight, installation and other costs such as insurance and duties.</p>
    <div class="row">
      <label class="f">Useful life (years)<input v-model.number="form.useful_life_years" type="number" min="1" max="100" inputmode="numeric" /></label>
      <label class="f">
        Status
        <select v-model="form.status">
          <option v-for="o in options.data.value?.statuses ?? []" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
      </label>
    </div>
    <label class="f">
      Condition
      <select v-model="form.condition">
        <option value="">Not recorded</option>
        <option v-for="o in options.data.value?.conditions ?? []" :key="o.value" :value="o.value">{{ o.label }}</option>
      </select>
    </label>
    <label class="f">Remarks<textarea v-model="form.remarks" rows="2" maxlength="1000" /></label>
    <p v-if="error" class="err small" role="alert">{{ error }}</p>
    <div class="acts">
      <button class="btn p" type="submit" :disabled="saving">{{ saving ? 'Saving…' : m ? 'Save machine' : 'Add machine' }}</button>
      <button class="btn" type="button" :disabled="saving" @click="emit('cancel')">Cancel</button>
    </div>
  </form>
</template>

<style scoped>
.mform { display: grid; gap: 12px; padding: 10px 0; align-content: start; }
.mform p { margin: 0; }
.row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.f { display: grid; gap: 6px; font-size: 13px; font-weight: 600; }
.f small { font-weight: 400; }
.f textarea { border: 1px solid var(--line); border-radius: 6px; padding: 10px 12px; background: var(--card); font: inherit; font-size: 16px; font-weight: 400; resize: vertical; }
.f :is(input, select, textarea)[aria-invalid='true'] { border-color: var(--red); }
.err { color: var(--red); font-weight: 400; }
.acts { display: flex; gap: 10px; }
.acts .btn { flex: 1; }
</style>
