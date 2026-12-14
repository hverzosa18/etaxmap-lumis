<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import SettingsActions from './SettingsActions.vue'
import { DEFAULT_MAP_COLORS } from '@/data/reference'
import { useLgu } from '@/composables/useLgu'
import { errorMessages, type LguConfig } from '@/lib/api'
import { useToastStore } from '@/stores/toast'

/**
 * Tax map colours by assessment and tax status (plan Day 47). Class colours are set on the
 * Classification codes tab.
 */
const toast = useToastStore()
const { lgu, saveConfig } = useLgu()

type Colors = LguConfig['map_colors']
const copy = (c: Colors): Colors => ({ assessment: { ...c.assessment }, tax: { ...c.tax } })
const fromLgu = () => copy(lgu.value?.config.map_colors ?? DEFAULT_MAP_COLORS)
const draft = ref<Colors>(fromLgu())
const reset = () => (draft.value = fromLgu())
watch(lgu, reset, { immediate: true })
const dirty = computed(() => JSON.stringify(draft.value) !== JSON.stringify(fromLgu()))
const isDefault = computed(() => JSON.stringify(draft.value) === JSON.stringify(DEFAULT_MAP_COLORS))
const errors = ref<string[]>([])

const GROUPS = [
  {
    key: 'assessment' as const,
    title: 'Assessment status',
    items: [
      { key: 'assessed', label: 'Assessed' },
      { key: 'for_appraisal', label: 'For appraisal' },
      { key: 'unassessed', label: 'Unassessed' },
      { key: 'draft', label: 'Draft' },
    ],
  },
  {
    key: 'tax' as const,
    title: 'Tax status (Assessors and Treasurers only)',
    items: [
      { key: 'paid', label: 'Paid' },
      { key: 'unpaid', label: 'Unpaid' },
      { key: 'delinquent', label: 'Delinquent' },
      { key: 'none', label: 'No status' },
    ],
  },
]
/** Read and write one colour of the draft by group and status key. */
const colorOf = (group: 'assessment' | 'tax', key: string) => (draft.value[group] as Record<string, string>)[key]
const setColor = (group: 'assessment' | 'tax', key: string, value: string) => ((draft.value[group] as Record<string, string>)[key] = value.toUpperCase())

async function save() {
  if (!lgu.value) return
  errors.value = []
  try {
    await saveConfig.mutateAsync({ ...lgu.value.config, map_colors: copy(draft.value) })
    toast.show('Map colours saved')
  } catch (e) {
    errors.value = errorMessages(e)
  }
}
</script>

<template>
  <div class="chead">
    <div>
      <h2>Map colours</h2>
      <div class="mute small">Fill colours on the Tax Map when colouring by status. Class colours are on the Classification codes tab.</div>
    </div>
    <button class="btn sm" :disabled="isDefault" @click="draft = copy(DEFAULT_MAP_COLORS)">Use default colours</button>
  </div>
  <div class="groups">
    <section v-for="g in GROUPS" :key="g.key" class="grp">
      <h3>{{ g.title }}</h3>
      <label v-for="i in g.items" :key="i.key" class="row">
        <input
          type="color"
          class="swatch"
          :value="colorOf(g.key, i.key)"
          :aria-label="`Colour for ${i.label}`"
          @input="setColor(g.key, i.key, ($event.target as HTMLInputElement).value)"
        />
        <span class="name">{{ i.label }}</span>
        <span class="mono small mute">{{ colorOf(g.key, i.key) }}</span>
        <span class="chip" :style="{ background: colorOf(g.key, i.key) }" aria-hidden="true" />
      </label>
    </section>
  </div>
  <SettingsActions :dirty="dirty" :busy="saveConfig.isPending.value" :errors="errors" @save="save" @discard="reset" />
</template>

<style scoped>
.groups { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 18px; padding: 0 20px 16px; }
.grp h3 { font-size: 13px; color: var(--head); margin: 0 0 8px; }
.row { display: grid; grid-template-columns: 40px 1fr auto 44px; gap: 10px; align-items: center; min-height: 40px; font-size: 13px; }
.swatch { width: 36px; height: 30px; border: 1px solid var(--line); border-radius: 4px; padding: 2px; background: none; cursor: pointer; }
.chip { width: 44px; height: 22px; border: 1px solid #7a6a45; border-radius: 2px; opacity: 0.85; }
</style>
