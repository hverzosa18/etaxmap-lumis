<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { PAPERS, SCALES, printErrorMessage, printTaxMap, saveBlob, type Paper } from '@/lib/prints'
import type { ColorBy } from '@/data/reference'
import { useToastStore } from '@/stores/toast'

/**
 * Print the tax map (plan Day 51): the view on screen as a PDF map sheet, with a title block,
 * north arrow, scale bar and legend, at a standard scale. The server draws it, so it is the
 * same on any computer and needs no base map.
 */
const props = defineProps<{ bbox: () => [number, number, number, number] | null; colorBy: ColorBy; colorLabel: string }>()
const open = defineModel<boolean>('open', { required: true })
const toast = useToastStore()

const dialog = ref<HTMLDialogElement | null>(null)
watch(open, (on) => (on ? dialog.value?.showModal() : dialog.value?.close()), { flush: 'post' })

// The last choices are kept for the next print on this device.
const SAVED = 'taxmap.print'
const saved = (() => {
  try {
    return JSON.parse(localStorage.getItem(SAVED) ?? '{}') as Partial<{ paper: Paper; orientation: 'portrait' | 'landscape'; labels: boolean }>
  } catch {
    return {}
  }
})()
const paper = ref<Paper>(saved.paper ?? 'a3')
const orientation = ref<'portrait' | 'landscape'>(saved.orientation ?? 'landscape')
const scale = ref<number | null>(null)
const labels = ref(saved.labels ?? true)
const title = ref('')
const busy = ref(false)
const error = ref('')

const scaleLabel = (s: number) => `1:${s.toLocaleString()}`
const summary = computed(() => `Colours by ${props.colorLabel.toLowerCase()}, as on the map.`)

async function print() {
  const bbox = props.bbox()
  if (!bbox) return
  busy.value = true
  error.value = ''
  localStorage.setItem(SAVED, JSON.stringify({ paper: paper.value, orientation: orientation.value, labels: labels.value }))
  try {
    const { blob, fileName } = await printTaxMap({
      bbox,
      paper: paper.value,
      orientation: orientation.value,
      scale: scale.value,
      color_by: props.colorBy,
      labels: labels.value,
      title: title.value.trim(),
    })
    saveBlob(blob, fileName)
    toast.show(`Saved ${fileName}`)
    open.value = false
  } catch (e) {
    error.value = await printErrorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <dialog ref="dialog" class="dlg" aria-labelledby="print-title" @close="open = false">
    <div class="dh">
      <h2 id="print-title">Print tax map</h2>
      <button class="x" aria-label="Close" @click="open = false">✕</button>
    </div>
    <p class="mute small">The area on screen as a PDF map sheet with title block, north arrow, scale bar and legend. {{ summary }}</p>

    <div class="grid">
      <label class="f wide">
        <span>Title</span>
        <input v-model="title" type="text" maxlength="120" placeholder="Tax Map" />
      </label>
      <label class="f">
        <span>Paper</span>
        <select v-model="paper">
          <option v-for="p in PAPERS" :key="p.key" :value="p.key">{{ p.label }}</option>
        </select>
      </label>
      <fieldset class="f">
        <legend>Orientation</legend>
        <div class="seg">
          <button type="button" :class="{ on: orientation === 'landscape' }" :aria-pressed="orientation === 'landscape'" @click="orientation = 'landscape'">Landscape</button>
          <button type="button" :class="{ on: orientation === 'portrait' }" :aria-pressed="orientation === 'portrait'" @click="orientation = 'portrait'">Portrait</button>
        </div>
      </fieldset>
      <label class="f">
        <span>Scale</span>
        <select v-model="scale">
          <option :value="null">Fit the area on screen</option>
          <option v-for="s in SCALES" :key="s" :value="s">{{ scaleLabel(s) }}</option>
        </select>
      </label>
      <label class="f chk">
        <input v-model="labels" type="checkbox" />
        <span>Parcel numbers on parcels big enough to read</span>
      </label>
    </div>
    <p v-if="error" class="err small" role="alert">{{ error }}</p>
    <div class="acts">
      <button class="btn p" :disabled="busy" @click="print">{{ busy ? 'Preparing the PDF…' : 'Print to PDF' }}</button>
      <span class="mute small">Print the PDF at actual size (100%) for the scale to be true.</span>
    </div>
  </dialog>
</template>

<style scoped>
.dlg { margin: auto; width: min(520px, calc(100vw - 32px)); border: 1px solid var(--line); border-radius: 10px; padding: 20px 22px; background: var(--card); color: var(--ink); box-shadow: 0 12px 40px #0003; }
.dlg::backdrop { background: #0f172a66; }
.dh { display: flex; align-items: center; justify-content: space-between; }
.dh h2 { margin: 0; font-size: 18px; color: var(--head); }
.x { border: 0; background: none; font-size: 16px; cursor: pointer; color: var(--mute); padding: 6px; }
.grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin: 14px 0; }
.f { display: grid; gap: 4px; font-size: 13px; border: 0; padding: 0; margin: 0; min-width: 0; }
.f > span, .f legend { font-weight: 600; color: var(--head); font-size: 12px; padding: 0; }
.f input[type='text'], .f select { border: 1px solid var(--line); border-radius: 6px; padding: 8px 10px; font: inherit; background: var(--card); color: var(--ink); min-height: 38px; }
.wide, .chk { grid-column: 1 / -1; }
.chk { display: flex; gap: 8px; align-items: center; }
.chk input { accent-color: var(--navy); }
.chk span { font-weight: 400; color: var(--ink); font-size: 13px; }
.seg { display: flex; background: var(--soft); border-radius: 6px; padding: 3px; }
.seg button { flex: 1; border: 0; background: none; padding: 7px 4px; border-radius: 4px; font-size: 12px; font-weight: 600; color: var(--mute); cursor: pointer; min-height: 32px; }
.seg button.on { background: var(--card); color: var(--head); box-shadow: 0 1px 2px #0002; }
.acts { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
.err { color: var(--red); }
</style>
