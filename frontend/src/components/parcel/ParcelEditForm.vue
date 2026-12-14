<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import axios from 'axios'
import { useQueryClient } from '@tanstack/vue-query'
import OwnerPicker from '@/components/parcel/OwnerPicker.vue'
import { CLASSIFICATIONS, NOT_CLASSIFIED } from '@/data/reference'
import { errorMessage, fieldErrors } from '@/lib/api'
import { ASSESSMENT_LABELS, EDITABLE_ASSESSMENT, updateParcel, type ApiParcel, type ParcelChanges } from '@/lib/parcels'
import { useBarangays } from '@/composables/useBarangays'
import { useLgu } from '@/composables/useLgu'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

/**
 * Edits a parcel's details (plan Day 23). Sends only what changed, with the version it started
 * from: if someone else saved in between, the server refuses (409) instead of overwriting them.
 * The server checks every permission again and records each save in the audit log.
 */
const props = defineProps<{ parcel: ApiParcel }>()
const emit = defineEmits<{ saved: [parcel: ApiParcel]; cancel: [] }>()
const session = useSessionStore()
const toast = useToastStore()
const queryClient = useQueryClient()
const { barangays } = useBarangays()
const { lgu } = useLgu()

const classes = computed(
  () => lgu.value?.config.classifications ?? Object.entries(CLASSIFICATIONS).map(([code, v]) => ({ code, name: v.name, color: v.color })),
)
// A PIN typed by hand needs an Assessor (plan Day 40); others use PIN Assignment.
const canAssignPin = computed(() => session.can('pins.override.approve'))
const assessed = computed(() => props.parcel.assessment_status === 'assessed')

const text = (v: string | null) => v ?? ''
const form = reactive({
  pin: text(props.parcel.pin),
  barangay_id: props.parcel.barangay_id,
  lot_no: text(props.parcel.lot_no),
  block_no: text(props.parcel.block_no),
  survey_no: text(props.parcel.survey_no),
  title_no: text(props.parcel.title_no),
  owner: props.parcel.owner ?? null,
  classification: props.parcel.classification,
  titled_area_sqm: props.parcel.titled_area_sqm === null ? '' : String(props.parcel.titled_area_sqm),
  assessment_status: props.parcel.assessment_status,
  remarks: text(props.parcel.remarks),
})

const errors = ref<Record<string, string>>({})
const conflict = ref(false)
const saving = ref(false)

/** The fields that differ from the saved parcel, in the API's shape. */
function changes(): ParcelChanges {
  const p = props.parcel
  const out: ParcelChanges = {}
  const str = (v: string) => (v.trim() === '' ? null : v.trim())
  if (canAssignPin.value && str(form.pin) !== p.pin) out.pin = str(form.pin)
  if (form.barangay_id !== p.barangay_id) out.barangay_id = form.barangay_id
  for (const k of ['lot_no', 'block_no', 'survey_no', 'title_no', 'remarks'] as const) if (str(form[k]) !== p[k]) out[k] = str(form[k])
  if ((form.owner?.id ?? null) !== p.owner_id) out.owner_id = form.owner?.id ?? null
  if (form.classification !== p.classification) out.classification = form.classification
  const area = form.titled_area_sqm.trim() === '' ? null : Number(form.titled_area_sqm.replace(/,/g, ''))
  if (area !== p.titled_area_sqm) out.titled_area_sqm = area
  if (!assessed.value && form.assessment_status !== p.assessment_status) out.assessment_status = form.assessment_status
  return out
}

async function save() {
  const body = changes()
  if (!Object.keys(body).length) return emit('cancel')
  errors.value = {}
  conflict.value = false
  saving.value = true
  try {
    const saved = await updateParcel(props.parcel.id, props.parcel.version, body)
    queryClient.setQueryData(['parcel', saved.id], saved)
    queryClient.invalidateQueries({ queryKey: ['parcels'] })
    queryClient.invalidateQueries({ queryKey: ['parcel', saved.id, 'history'] })
    toast.show(saved.warnings[0]?.message ?? 'Parcel saved')
    emit('saved', saved)
  } catch (e) {
    const status = axios.isAxiosError(e) ? e.response?.status : undefined
    if (status === 409) conflict.value = true
    else if (status === 422) errors.value = fieldErrors(e, { owner_id: 'owner' })
    else toast.show(errorMessage(e, 'The parcel could not be saved. Try again.'))
  } finally {
    saving.value = false
  }
}

/** Loads the version someone else saved; the form starts again from it. */
async function reload() {
  await queryClient.invalidateQueries({ queryKey: ['parcel', props.parcel.id] })
  emit('cancel')
}
</script>

<template>
  <form class="pe" novalidate @submit.prevent="save">
    <div v-if="conflict" class="note bad" role="alert">
      <span>Someone else saved this parcel while you were editing. Your changes were not saved.</span>
      <button type="button" class="btn" @click="reload">Load their version</button>
    </div>

    <label class="f">PIN
      <input v-model="form.pin" class="mono" :disabled="!canAssignPin" :aria-invalid="!!errors.pin" inputmode="numeric" />
      <small v-if="errors.pin" class="err">{{ errors.pin }}</small>
      <small v-else-if="!canAssignPin" class="mute">New PINs are given on the PIN Assignment screen; only an Assessor changes one here.</small>
    </label>
    <label class="f">Barangay
      <select v-model="form.barangay_id" :aria-invalid="!!errors.barangay_id">
        <option v-for="b in barangays" :key="b.id" :value="b.id">{{ b.name }}</option>
      </select>
      <small v-if="errors.barangay_id" class="err">{{ errors.barangay_id }}</small>
    </label>
    <div class="two">
      <label class="f">Lot no.<input v-model="form.lot_no" :aria-invalid="!!errors.lot_no" /><small v-if="errors.lot_no" class="err">{{ errors.lot_no }}</small></label>
      <label class="f">Block no.<input v-model="form.block_no" :aria-invalid="!!errors.block_no" /><small v-if="errors.block_no" class="err">{{ errors.block_no }}</small></label>
    </div>
    <label class="f">Survey no.<input v-model="form.survey_no" :aria-invalid="!!errors.survey_no" /><small v-if="errors.survey_no" class="err">{{ errors.survey_no }}</small></label>
    <label class="f">Title no. (TCT/OCT)<input v-model="form.title_no" :aria-invalid="!!errors.title_no" /><small v-if="errors.title_no" class="err">{{ errors.title_no }}</small></label>
    <div class="f">
      <span>Declared owner</span>
      <OwnerPicker v-model="form.owner" :error="errors.owner" />
      <small v-if="errors.owner" class="err">{{ errors.owner }}</small>
    </div>
    <label class="f">Classification
      <select v-model="form.classification" :aria-invalid="!!errors.classification">
        <option v-if="form.classification === null" :value="null" disabled>{{ NOT_CLASSIFIED }}: choose one</option>
        <option v-for="c in classes" :key="c.code" :value="c.code">{{ c.name }} ({{ c.code }})</option>
      </select>
      <small v-if="errors.classification" class="err">{{ errors.classification }}</small>
    </label>
    <label class="f">Titled area (m²)
      <input v-model="form.titled_area_sqm" inputmode="decimal" :aria-invalid="!!errors.titled_area_sqm" />
      <small v-if="errors.titled_area_sqm" class="err">{{ errors.titled_area_sqm }}</small>
    </label>
    <label class="f">Assessment status
      <input v-if="assessed" value="Assessed (set when the FAAS was approved)" disabled />
      <select v-else v-model="form.assessment_status" :aria-invalid="!!errors.assessment_status">
        <option v-for="s in EDITABLE_ASSESSMENT" :key="s" :value="s">{{ ASSESSMENT_LABELS[s] }}</option>
      </select>
      <small v-if="errors.assessment_status" class="err">{{ errors.assessment_status }}</small>
    </label>
    <label class="f">Remarks
      <textarea v-model="form.remarks" rows="3" :aria-invalid="!!errors.remarks" />
      <small v-if="errors.remarks" class="err">{{ errors.remarks }}</small>
    </label>

    <div class="acts">
      <button type="button" class="btn" @click="emit('cancel')">Cancel</button>
      <button type="submit" class="btn p" :disabled="saving">{{ saving ? 'Saving…' : 'Save changes' }}</button>
    </div>
  </form>
</template>

<style scoped>
.pe { display: grid; gap: 14px; padding: 16px 20px; overflow: auto; flex: 1; align-content: start; }
.f { display: grid; gap: 6px; font-size: 13px; font-weight: 600; }
.f textarea { border: 1px solid var(--line); border-radius: 6px; padding: 10px 12px; background: var(--card); font: inherit; font-size: 16px; font-weight: 400; resize: vertical; }
.f :is(input, select, textarea)[aria-invalid='true'] { border-color: var(--red); }
.f small { font-weight: 400; }
.err { color: var(--red); }
.two { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.note.bad { background: var(--redBg); color: var(--red); display: grid; gap: 8px; }
.acts { display: flex; gap: 10px; position: sticky; bottom: -16px; background: var(--card); padding: 12px 0 4px; }
.acts .btn { flex: 1; }
</style>
