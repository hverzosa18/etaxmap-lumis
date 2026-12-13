<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import SettingsActions from './SettingsActions.vue'
import { useLgu } from '@/composables/useLgu'
import { plainCopy } from '@/lib/copy'
import { errorMessages, type LguConfig, type PinSegmentKey } from '@/lib/api'
import { useToastStore } from '@/stores/toast'

const LABELS: Record<PinSegmentKey, string> = {
  province: 'Province',
  municipality: 'Mun. / city',
  district: 'District',
  barangay: 'Barangay',
  section: 'Section',
  parcel: 'Parcel',
}
const LETTER: Record<PinSegmentKey, string> = { province: 'P', municipality: 'M', district: 'D', barangay: 'B', section: 'S', parcel: 'N' }

const toast = useToastStore()
const { lgu, saveConfig } = useLgu()
const draft = ref<LguConfig['pin_format']>({ separator: '-', segments: [] })
const reset = () => lgu.value && (draft.value = plainCopy(lgu.value.config.pin_format))
watch(lgu, reset, { immediate: true })
const dirty = computed(() => !!lgu.value && JSON.stringify(draft.value) !== JSON.stringify(lgu.value.config.pin_format))
const errors = ref<string[]>([])

const template = computed(() =>
  draft.value.segments.map((s) => LETTER[s.key].repeat(s.length)).join(draft.value.separator),
)
const unused = computed(() => (Object.keys(LABELS) as PinSegmentKey[]).filter((k) => !draft.value.segments.some((s) => s.key === k)))

function move(i: number, by: number) {
  const s = draft.value.segments
  const j = i + by
  if (j < 0 || j >= s.length) return
  ;[s[i], s[j]] = [s[j]!, s[i]!]
}

async function save() {
  if (!lgu.value) return
  errors.value = []
  try {
    await saveConfig.mutateAsync({ ...lgu.value.config, pin_format: draft.value })
    toast.show('PIN format saved')
  } catch (e) {
    errors.value = errorMessages(e)
  }
}
</script>

<template>
  <div class="chead">
    <div>
      <h2>PIN format</h2>
      <div class="mute small">Confirm the digit layout against one of your existing Tax Declarations. Changes apply to new PINs only.</div>
    </div>
  </div>
  <div class="pinwrap">
    <div class="tpl mono">{{ template }}</div>
    <table>
      <thead><tr><th>Order</th><th>Segment</th><th>Digits</th><th /></tr></thead>
      <tbody>
        <tr v-for="(seg, i) in draft.segments" :key="seg.key">
          <td class="ord">
            <button class="btn sm" :disabled="i === 0" aria-label="Move up" @click="move(i, -1)">↑</button>
            <button class="btn sm" :disabled="i === draft.segments.length - 1" aria-label="Move down" @click="move(i, 1)">↓</button>
          </td>
          <td><b>{{ LABELS[seg.key] }}</b></td>
          <td><input v-model.number="seg.length" type="number" min="1" max="5" class="num" :aria-label="`${LABELS[seg.key]} digits`" /></td>
          <td>
            <button v-if="!['barangay', 'section', 'parcel'].includes(seg.key)" class="btn sm d" @click="draft.segments.splice(i, 1)">Remove</button>
          </td>
        </tr>
      </tbody>
    </table>
    <div class="row">
      <label class="f inline">Separator
        <select v-model="draft.separator"><option value="-">Hyphen (-)</option><option value="">None</option></select>
      </label>
      <label v-if="unused.length" class="f inline">Add segment
        <select @change="(e) => { const k = (e.target as HTMLSelectElement).value as PinSegmentKey; if (k) draft.segments.unshift({ key: k, length: 2 }); (e.target as HTMLSelectElement).value = '' }">
          <option value="">Choose…</option>
          <option v-for="k in unused" :key="k" :value="k">{{ LABELS[k] }}</option>
        </select>
      </label>
    </div>
    <div class="note"><span>ⓘ</span><span>Barangay, section and parcel are required. Building and machinery PINs add a 4-digit suffix to the land PIN.</span></div>
  </div>
  <SettingsActions :dirty="dirty" :busy="saveConfig.isPending.value" :errors="errors" @save="save" @discard="reset" />
</template>

<style scoped>
.pinwrap { padding: 0 20px 16px; display: grid; gap: 14px; }
.tpl { font-size: 24px; color: var(--head); padding: 12px 16px; background: var(--soft); border: 1px solid var(--line); border-radius: 6px; letter-spacing: 1px; }
.ord { display: flex; gap: 4px; }
.num { width: 70px; }
.sm { padding: 4px 10px; min-height: 30px; }
.row { display: flex; gap: 16px; flex-wrap: wrap; }
.inline { min-width: 200px; }
</style>
