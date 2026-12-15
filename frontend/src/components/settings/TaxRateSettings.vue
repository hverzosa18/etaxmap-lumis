<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import SettingsActions from './SettingsActions.vue'
import { useLgu } from '@/composables/useLgu'
import { errorMessages } from '@/lib/api'
import { useToastStore } from '@/stores/toast'

const toast = useToastStore()
const { lgu, saveConfig } = useLgu()

type Draft = { basic: string; sef: string; dep: string; residual: string; ordinance: string; year: string; tolerance: string }
const blank = (v: number | null | undefined) => (v === null || v === undefined ? '' : String(v))
const draft = ref<Draft>({ basic: '', sef: '', dep: '', residual: '', ordinance: '', year: '', tolerance: '' })
const fromLgu = (): Draft => {
  const c = lgu.value?.config
  return {
    basic: blank(c?.tax_rates.basic_percent),
    sef: blank(c?.tax_rates.sef_percent),
    dep: blank(c?.machinery.depreciation_percent_per_year),
    residual: blank(c?.machinery.minimum_residual_percent),
    ordinance: c?.active_smv?.ordinance_no ?? '',
    year: blank(c?.active_smv?.effective_year),
    tolerance: blank(c?.mapping.area_tolerance_percent),
  }
}
const reset = () => (draft.value = fromLgu())
watch(lgu, reset, { immediate: true })
const dirty = computed(() => JSON.stringify(draft.value) !== JSON.stringify(fromLgu()))
const errors = ref<string[]>([])

const num = (s: string) => (s.trim() === '' ? null : Number(s))

async function save() {
  if (!lgu.value) return
  errors.value = []
  const d = draft.value
  if ((d.ordinance.trim() === '') !== (d.year.trim() === '')) {
    errors.value = ['Enter both the SMV ordinance number and its effective year, or leave both empty.']
    return
  }
  try {
    await saveConfig.mutateAsync({
      ...lgu.value.config,
      tax_rates: { basic_percent: num(d.basic), sef_percent: num(d.sef) },
      machinery: { depreciation_percent_per_year: num(d.dep), minimum_residual_percent: num(d.residual) },
      active_smv: d.ordinance.trim() ? { ordinance_no: d.ordinance.trim(), effective_year: Number(d.year) } : null,
      // Keep the mapping settings this tab does not show (overlap tolerance).
      mapping: { ...lgu.value.config.mapping, area_tolerance_percent: num(d.tolerance) ?? 10 },
    })
    toast.show('Tax rates saved')
  } catch (e) {
    errors.value = errorMessages(e)
  }
}
</script>

<template>
  <div class="chead">
    <div>
      <h2>Tax rates</h2>
      <div class="mute small">From your LGU's tax ordinance; applied to assessed value when computing real property tax</div>
    </div>
  </div>
  <div class="form">
    <label class="f">Basic real property tax (%)<input v-model="draft.basic" inputmode="decimal" placeholder="e.g. 2.00" /></label>
    <label class="f">Special Education Fund (%)<input v-model="draft.sef" inputmode="decimal" placeholder="e.g. 1.00" /></label>
    <label class="f">Active SMV ordinance no.<input v-model="draft.ordinance" placeholder="e.g. Ord. No. 12, s. 2024" maxlength="60" /></label>
    <label class="f">SMV effective year<input v-model="draft.year" inputmode="numeric" placeholder="e.g. 2025" maxlength="4" /></label>
    <label class="f">Machinery depreciation per year (%, at most 5)<input v-model="draft.dep" inputmode="decimal" placeholder="5" /></label>
    <label class="f">Minimum residual value (%, at least 20)<input v-model="draft.residual" inputmode="decimal" placeholder="20" /></label>
    <label class="f">Mapped vs titled area tolerance (%)<input v-model="draft.tolerance" inputmode="decimal" placeholder="10" /></label>
  </div>
  <div class="note rates"><span>ⓘ</span><span>Basic RPT is capped at 1% for provinces and 2% for cities and Metro Manila municipalities (RA 7160, Sec. 233); SEF at 1% (Sec. 235).</span></div>
  <SettingsActions :dirty="dirty" :busy="saveConfig.isPending.value" :errors="errors" @save="save" @discard="reset" />
</template>

<style scoped>
.rates { margin: 0 20px 12px; }
</style>
