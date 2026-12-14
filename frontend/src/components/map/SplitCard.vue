<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import type { LineString, MultiLineString } from 'geojson'
import type { MapTools } from '@/composables/useMapTools'
import { errorMessage, fieldErrors } from '@/lib/api'
import { formatArea } from '@/lib/geometry'
import { previewSplit, splitParcel, type ApiParcel, type SplitPreview } from '@/lib/parcels'
import { useToastStore } from '@/stores/toast'

/**
 * Splitting a parcel (plan Day 36): draw one or more lines across it, see the pieces, then split.
 * The pieces become draft parcels without PINs; the parcel keeps its PIN and is retired.
 */
const props = defineProps<{ tools: MapTools; parcel: ApiParcel }>()
const emit = defineEmits<{ saved: [children: ApiParcel[]] }>()
const toast = useToastStore()
const queryClient = useQueryClient()

const lines = computed(() => props.tools.lines.value)
const blade = computed<LineString | MultiLineString | null>(() => {
  const l = lines.value
  if (!l.length) return null
  return l.length === 1 ? l[0]! : { type: 'MultiLineString', coordinates: l.map((x) => x.coordinates) }
})

const preview = ref<SplitPreview | null>(null)
const problem = ref('')
const checking = ref(false)
let seq = 0
watch(blade, async (b) => {
  preview.value = null
  problem.value = ''
  props.tools.showPreview([])
  if (!b) return
  const mine = ++seq
  checking.value = true
  try {
    const result = await previewSplit(props.parcel.id, props.parcel.version, b)
    if (mine !== seq) return
    preview.value = result
    props.tools.showPreview(result.pieces.map((p) => p.geometry))
    if (!result.valid) problem.value = 'The line does not cut the parcel into two pieces. Draw it right across, from outside to outside.'
  } catch (e) {
    if (mine !== seq) return
    problem.value = fieldErrors(e).line ?? errorMessage(e, 'The split could not be checked.')
  } finally {
    if (mine === seq) checking.value = false
  }
})

const saving = ref(false)
async function save() {
  if (!blade.value || !preview.value?.valid) return
  const name = props.parcel.pin ?? `draft parcel #${props.parcel.id}`
  if (!window.confirm(`Split ${name} into ${preview.value.pieces.length} parcels? ${props.parcel.pin ? 'Its PIN is retired and never given out again. ' : ''}The new parcels need PINs.`)) return
  saving.value = true
  try {
    const children = await splitParcel(props.parcel.id, props.parcel.version, blade.value)
    toast.show(`Split into ${children.length} draft parcels. Give them PINs on PIN Assignment.`)
    await Promise.all([queryClient.invalidateQueries({ queryKey: ['parcels'] }), queryClient.invalidateQueries({ queryKey: ['parcel', props.parcel.id] }), queryClient.invalidateQueries({ queryKey: ['pins'] })])
    emit('saved', children)
  } catch (e) {
    toast.show(fieldErrors(e).line ?? errorMessage(e, 'The parcel could not be split.'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="card" aria-label="Split parcel">
    <header>
      <b>Split · <span class="mono">{{ parcel.pin ?? 'Draft, no PIN' }}</span></b>
      <button class="x" aria-label="Stop splitting without saving" @click="tools.stop()">×</button>
    </header>
    <p class="mute small">
      Click to start a line outside the parcel, click across it, and click the last point again to finish. Lines snap to corners and
      edges. Draw more lines for more pieces. Ctrl+Z removes the last line, Esc stops.
    </p>
    <p v-if="!lines.length" class="small">Draw the first cutting line.</p>
    <template v-else>
      <p v-if="checking" class="small mute" aria-live="polite">Checking the pieces…</p>
      <p v-else-if="problem" class="small err" role="alert">{{ problem }}</p>
      <ol v-else-if="preview" class="small pieces">
        <li v-for="(p, i) in preview.pieces" :key="i">{{ formatArea(p.area_sqm) }}</li>
      </ol>
    </template>
    <div class="acts">
      <button class="btn" :disabled="!lines.length" @click="tools.undoLine()">Remove last line</button>
    </div>
    <div class="acts">
      <button class="btn p" :disabled="!preview?.valid || checking || saving" @click="save">
        {{ saving ? 'Splitting…' : preview?.valid ? `Split into ${preview.pieces.length}` : 'Split' }}
      </button>
      <button class="btn" :disabled="saving" @click="tools.stop()">Cancel</button>
    </div>
  </section>
</template>

<style scoped>
@import './card.css';
.err { color: #B42318; }
.pieces { margin: 0; padding-left: 20px; display: grid; gap: 2px; }
</style>
