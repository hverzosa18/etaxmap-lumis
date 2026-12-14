<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import type { MapTools } from '@/composables/useMapTools'
import { errorMessage, errorMessages } from '@/lib/api'
import { formatArea } from '@/lib/geometry'
import { mergeParcels, previewMerge, type ApiParcel, type MergePreview } from '@/lib/parcels'
import { useToastStore } from '@/stores/toast'

/**
 * Merging parcels (plan Day 37): click neighbouring parcels in one barangay, see the merged shape,
 * then merge. The result is one draft parcel without a PIN; the parcels merged are retired.
 */
const props = defineProps<{ tools: MapTools; picked: ApiParcel[]; loading: boolean }>()
const emit = defineEmits<{ remove: [id: number]; saved: [parcel: ApiParcel] }>()
const toast = useToastStore()
const queryClient = useQueryClient()

const preview = ref<MergePreview | null>(null)
const problem = ref<string[]>([])
const checking = ref(false)
let seq = 0
const key = computed(() => props.picked.map((p) => `${p.id}:${p.version}`).join(','))
watch(
  key,
  async () => {
    preview.value = null
    problem.value = []
    props.tools.showTargets(props.picked.flatMap((p) => (p.geometry ? [p.geometry] : [])))
    props.tools.showPreview([])
    if (props.picked.length < 2) return
    const mine = ++seq
    checking.value = true
    try {
      const result = await previewMerge(props.picked.map((p) => ({ id: p.id, version: p.version })))
      if (mine !== seq) return
      preview.value = result
      props.tools.showPreview([result.geometry])
    } catch (e) {
      if (mine === seq) problem.value = errorMessages(e)
    } finally {
      if (mine === seq) checking.value = false
    }
  },
  { immediate: true },
)

const saving = ref(false)
async function save() {
  if (!preview.value) return
  const names = props.picked.map((p) => p.pin ?? `draft #${p.id}`).join(', ')
  if (!window.confirm(`Merge ${names} into one parcel? Their PINs are retired and never given out again. The new parcel needs a PIN.`)) return
  saving.value = true
  try {
    const parcel = await mergeParcels(props.picked.map((p) => ({ id: p.id, version: p.version })))
    toast.show('Merged into one draft parcel. Give it a PIN on PIN Assignment.')
    await Promise.all([queryClient.invalidateQueries({ queryKey: ['parcels'] }), queryClient.invalidateQueries({ queryKey: ['parcel'] }), queryClient.invalidateQueries({ queryKey: ['pins'] })])
    emit('saved', parcel)
  } catch (e) {
    toast.show(errorMessage(e, 'The parcels could not be merged.'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="card" aria-label="Merge parcels">
    <header>
      <b>Merge parcels</b>
      <button class="x" aria-label="Stop merging without saving" @click="tools.stop()">×</button>
    </header>
    <p class="mute small">Click neighbouring parcels in one barangay to add or remove them. Esc stops.</p>
    <ul v-if="picked.length" class="small list">
      <li v-for="p in picked" :key="p.id">
        <span class="mono">{{ p.pin ?? `Draft #${p.id}` }}</span>
        <span class="mute">{{ p.area_sqm !== null ? formatArea(p.area_sqm) : '' }}</span>
        <button class="x sm" :aria-label="`Remove ${p.pin ?? p.id}`" @click="emit('remove', p.id)">×</button>
      </li>
    </ul>
    <p v-if="loading" class="small mute">Adding…</p>
    <p v-if="picked.length < 2" class="small">Pick {{ picked.length ? 'at least one more parcel' : 'two or more parcels' }}.</p>
    <p v-else-if="checking" class="small mute" aria-live="polite">Checking the merged shape…</p>
    <div v-else-if="problem.length" class="small err" role="alert"><div v-for="m in problem" :key="m">{{ m }}</div></div>
    <p v-else-if="preview" class="small">
      Merged: <b>{{ formatArea(preview.area_sqm) }}</b>
      <template v-if="preview.gap_closed"><br /><span class="mute">Small gaps between the parcels (under half a metre) are closed.</span></template>
    </p>
    <div class="acts">
      <button class="btn p" :disabled="!preview || checking || saving" @click="save">{{ saving ? 'Merging…' : `Merge ${picked.length || ''}` }}</button>
      <button class="btn" :disabled="saving" @click="tools.stop()">Cancel</button>
    </div>
  </section>
</template>

<style scoped>
@import './card.css';
.err { color: #B42318; }
.list { margin: 0; padding: 0; list-style: none; display: grid; gap: 4px; }
.list li { display: flex; gap: 8px; align-items: center; }
.list .mute { margin-left: auto; }
.x.sm { font-size: 16px; }
</style>
