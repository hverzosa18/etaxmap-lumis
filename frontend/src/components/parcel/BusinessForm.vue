<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useQuery } from '@tanstack/vue-query'
import { errorMessage } from '@/lib/api'
import type { ApiBuilding } from '@/lib/buildings'
import { createBusiness, fetchBusinessOptions, updateBusiness, type ApiBusiness, type BusinessFields } from '@/lib/businesses'
import { useToastStore } from '@/stores/toast'

/** Adding a business to a parcel by hand, or correcting one (plan Day 67). */
const props = defineProps<{ parcelId: number; business?: ApiBusiness | null; buildings: ApiBuilding[] }>()
const emit = defineEmits<{ saved: [business: ApiBusiness]; cancel: [] }>()
const toast = useToastStore()
const options = useQuery({ queryKey: ['business-options'], queryFn: fetchBusinessOptions, staleTime: 60_000 })

const b = props.business
const form = reactive({
  name: b?.name ?? '',
  kind: b?.kind ?? 'retail',
  building_id: b?.building_id ?? null,
  owner_name: b?.owner_name ?? '',
  tin: b?.tin ?? '',
  line_of_business: b?.line_of_business ?? '',
  address: b?.address ?? '',
  bpls_id: b?.bpls_id ?? '',
  permit_no: b?.permit_no ?? '',
  permit_year: b?.permit_year ?? null,
  permit_status: b?.permit_status ?? 'active',
  employees: b?.employees ?? null,
  capital: b?.capital ?? null,
  gross_sales: b?.gross_sales ?? null,
  registered_on: b?.registered_on ?? '',
  remarks: b?.remarks ?? '',
})
const errors = ref<Record<string, string>>({})
const error = ref('')
const saving = ref(false)
const today = new Date().toISOString().slice(0, 10)
const text = (v: string) => (v.trim() === '' ? null : v.trim())
const num = (v: number | string | null) => (v === '' || v === null ? null : Number(v))

async function save() {
  saving.value = true
  error.value = ''
  errors.value = {}
  const fields: BusinessFields = {
    name: form.name.trim(),
    kind: form.kind,
    building_id: form.building_id,
    owner_name: text(form.owner_name),
    tin: text(form.tin),
    line_of_business: text(form.line_of_business),
    address: text(form.address),
    bpls_id: text(form.bpls_id),
    permit_no: text(form.permit_no),
    permit_year: num(form.permit_year),
    permit_status: form.permit_status,
    employees: num(form.employees),
    capital: num(form.capital),
    gross_sales: num(form.gross_sales),
    registered_on: text(form.registered_on),
    remarks: text(form.remarks),
  }
  try {
    const saved = b ? await updateBusiness(b.id, b.version, fields) : await createBusiness(props.parcelId, fields)
    toast.show(b ? 'Business saved' : 'Business added')
    emit('saved', saved)
  } catch (e) {
    const data = (e as { response?: { data?: { errors?: Record<string, string[]> } } }).response?.data
    if (data?.errors) errors.value = Object.fromEntries(Object.entries(data.errors).map(([k, v]) => [k, v[0] ?? '']))
    error.value = errorMessage(e, 'The business could not be saved.')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <form class="bzform" @submit.prevent="save">
    <b>{{ b ? 'Edit business' : 'Add a business' }}</b>
    <p v-if="b && b.source !== 'manual'" class="mute small">This business comes from the BPLS. The next import or sync may change what you correct here; correct it in the BPLS too.</p>
    <label class="f">
      Business name
      <input v-model="form.name" maxlength="200" required :aria-invalid="!!errors.name" />
      <small v-if="errors.name" class="err">{{ errors.name }}</small>
    </label>
    <div class="row">
      <label class="f">
        Category
        <select v-model="form.kind">
          <option v-for="o in options.data.value?.kinds ?? []" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
      </label>
      <label class="f">
        In building
        <select v-model="form.building_id" :aria-invalid="!!errors.building_id">
          <option :value="null">Not in a building</option>
          <option v-for="g in buildings" :key="g.id" :value="g.id">{{ g.label ?? `Building #${g.id}` }}</option>
        </select>
        <small v-if="errors.building_id" class="err">{{ errors.building_id }}</small>
      </label>
    </div>
    <label class="f">Line of business<input v-model="form.line_of_business" maxlength="200" placeholder="e.g. Bakery, Hardware" /></label>
    <div class="row">
      <label class="f">Owner<input v-model="form.owner_name" maxlength="200" /></label>
      <label class="f">
        TIN
        <input v-model="form.tin" maxlength="20" placeholder="123-456-789-000" :aria-invalid="!!errors.tin" />
        <small v-if="errors.tin" class="err">{{ errors.tin }}</small>
      </label>
    </div>
    <label class="f">Address<input v-model="form.address" maxlength="300" /></label>
    <div class="row">
      <label class="f">
        BPLS ID
        <input v-model="form.bpls_id" maxlength="60" :aria-invalid="!!errors.bpls_id" />
        <small v-if="errors.bpls_id" class="err">{{ errors.bpls_id }}</small>
      </label>
      <label class="f">Permit no.<input v-model="form.permit_no" maxlength="60" /></label>
    </div>
    <div class="row">
      <label class="f">
        Permit year
        <input v-model.number="form.permit_year" type="number" min="1950" inputmode="numeric" :aria-invalid="!!errors.permit_year" />
        <small v-if="errors.permit_year" class="err">{{ errors.permit_year }}</small>
      </label>
      <label class="f">
        Status
        <select v-model="form.permit_status">
          <option v-for="o in options.data.value?.statuses ?? []" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
      </label>
    </div>
    <div class="row">
      <label class="f">Employees<input v-model.number="form.employees" type="number" min="0" inputmode="numeric" /></label>
      <label class="f">
        Registered on
        <input v-model="form.registered_on" type="date" :max="today" :aria-invalid="!!errors.registered_on" />
        <small v-if="errors.registered_on" class="err">{{ errors.registered_on }}</small>
      </label>
    </div>
    <div class="row">
      <label class="f">Capital (₱)<input v-model.number="form.capital" type="number" min="0" step="0.01" inputmode="decimal" /></label>
      <label class="f">Gross sales (₱)<input v-model.number="form.gross_sales" type="number" min="0" step="0.01" inputmode="decimal" /></label>
    </div>
    <label class="f">Remarks<textarea v-model="form.remarks" rows="2" maxlength="1000" /></label>
    <p v-if="error" class="err small" role="alert">{{ error }}</p>
    <div class="acts">
      <button class="btn p" type="submit" :disabled="saving">{{ saving ? 'Saving…' : b ? 'Save business' : 'Add business' }}</button>
      <button class="btn" type="button" :disabled="saving" @click="emit('cancel')">Cancel</button>
    </div>
  </form>
</template>

<style scoped>
.bzform { display: grid; gap: 12px; padding: 10px 0; align-content: start; }
.bzform p { margin: 0; }
.row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.f { display: grid; gap: 6px; font-size: 13px; font-weight: 600; }
.f small { font-weight: 400; }
.f textarea { border: 1px solid var(--line); border-radius: 6px; padding: 10px 12px; background: var(--card); font: inherit; font-size: 16px; font-weight: 400; resize: vertical; }
.f :is(input, select, textarea)[aria-invalid='true'] { border-color: var(--red); }
.err { color: var(--red); font-weight: 400; }
.acts { display: flex; gap: 10px; }
.acts .btn { flex: 1; }
</style>
