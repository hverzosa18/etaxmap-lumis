<script setup lang="ts">
import { ref } from 'vue'
import { errorMessage } from '@/lib/api'
import { retireParcel, type ApiParcel } from '@/lib/parcels'
import { useToastStore } from '@/stores/toast'

/**
 * Retiring a parcel on its own (Assessors): a duplicate, one recorded in error, or land taken by
 * a road. It leaves the map but keeps its record, history and PIN; the PIN is never reused.
 */
const props = defineProps<{ parcel: ApiParcel }>()
const emit = defineEmits<{ retired: [parcel: ApiParcel]; cancel: [] }>()
const toast = useToastStore()

const REASONS = ['Duplicate of another parcel', 'Recorded in error', 'Taken by a road or public works', 'No longer exists on the ground']
const reason = ref('')
const saving = ref(false)
const error = ref('')

async function retire() {
  const why = reason.value.trim()
  if (why.length < 3) {
    error.value = 'Say why the parcel is retired.'
    return
  }
  saving.value = true
  error.value = ''
  try {
    const p = await retireParcel(props.parcel.id, props.parcel.version, why)
    toast.show(`${p.pin ?? 'Parcel'} retired`)
    emit('retired', p)
  } catch (e) {
    error.value = errorMessage(e, 'The parcel could not be retired.')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <form class="retire" @submit.prevent="retire">
    <b>Retire {{ parcel.pin ?? 'this parcel' }}?</b>
    <p class="small">
      It leaves the map and can no longer be edited. Its record, history and PIN are kept, and the PIN is never given out again.
      An Assessor can restore it later.
    </p>
    <label class="f">
      Reason
      <input v-model="reason" list="retire-reasons" maxlength="200" placeholder="e.g. Duplicate of 116-01-003-02-064" required />
      <datalist id="retire-reasons"><option v-for="r in REASONS" :key="r" :value="r" /></datalist>
    </label>
    <p v-if="error" class="err small" role="alert">{{ error }}</p>
    <div class="acts">
      <button class="btn danger" type="submit" :disabled="saving">{{ saving ? 'Retiring…' : 'Retire parcel' }}</button>
      <button class="btn" type="button" :disabled="saving" @click="emit('cancel')">Cancel</button>
    </div>
  </form>
</template>

<style scoped>
.retire { display: grid; gap: 10px; padding: 14px; }
.retire p { margin: 0; line-height: 1.4; }
.f { display: grid; gap: 4px; font-size: 12px; font-weight: 600; }
.f input { font-weight: 400; }
.acts { display: flex; gap: 8px; flex-wrap: wrap; }
.danger { color: #B42318; border-color: #FDA29B; }
.err { color: #B42318; }
</style>
