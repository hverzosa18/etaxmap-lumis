<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import SettingsActions from './SettingsActions.vue'
import { useLgu } from '@/composables/useLgu'
import { errorMessages, fetchBarangays, updateBarangayPinCodes, type PinSegmentKey } from '@/lib/api'
import { useToastStore } from '@/stores/toast'

/**
 * The fixed parts of each PIN (plan Day 38): codes every barangay shares (e.g. the city code)
 * and each barangay's own (e.g. district and barangay code). The PIN generator joins them with
 * the section and the next parcel number.
 */
const LABELS: Partial<Record<PinSegmentKey, string>> = { province: 'Province', municipality: 'Mun. / city', district: 'District', barangay: 'Barangay' }

const toast = useToastStore()
const queryClient = useQueryClient()
const { lgu, saveConfig } = useLgu()
const brgys = useQuery({ queryKey: ['barangays'], queryFn: fetchBarangays, staleTime: 60_000 })

const segments = computed(() => (lgu.value?.config.pin_format.segments ?? []).filter((s) => s.key in LABELS))
type Codes = Partial<Record<PinSegmentKey, string>>
const shared = ref<Codes>({})
const own = ref<Record<number, Codes>>({})
function reset() {
  shared.value = { ...lgu.value?.config.pin_format.codes }
  own.value = Object.fromEntries((brgys.data.value ?? []).map((b) => [b.id, { ...b.pin_codes }]))
}
watch([lgu, () => brgys.data.value], reset, { immediate: true })

const clean = (c: Codes) => JSON.stringify(Object.fromEntries(Object.entries(c).filter(([, v]) => v).sort()))
const sharedDirty = computed(() => clean(shared.value) !== clean(lgu.value?.config.pin_format.codes ?? {}))
const changedBarangays = computed(() => (brgys.data.value ?? []).filter((b) => clean(own.value[b.id] ?? {}) !== clean(b.pin_codes)))
const dirty = computed(() => sharedDirty.value || changedBarangays.value.length > 0)
const missing = computed(() =>
  (brgys.data.value ?? []).filter((b) => segments.value.some((s) => !own.value[b.id]?.[s.key] && !shared.value[s.key])).length,
)

const busy = ref(false)
const errors = ref<string[]>([])
async function save() {
  if (!lgu.value) return
  busy.value = true
  errors.value = []
  try {
    if (sharedDirty.value) {
      const codes = Object.fromEntries(Object.entries(shared.value).filter(([, v]) => v)) as Codes
      const { separator, segments } = lgu.value.config.pin_format
      const pinFormat = Object.keys(codes).length ? { separator, segments, codes } : { separator, segments }
      await saveConfig.mutateAsync({ ...lgu.value.config, pin_format: pinFormat })
    }
    for (const b of changedBarangays.value) {
      const codes = Object.fromEntries(Object.entries(own.value[b.id] ?? {}).filter(([, v]) => v)) as Codes
      await updateBarangayPinCodes(b.id, codes)
    }
    await queryClient.invalidateQueries({ queryKey: ['barangays'] })
    toast.show('PIN codes saved')
  } catch (e) {
    errors.value = errorMessages(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="chead">
    <div>
      <h2>PIN codes</h2>
      <div class="mute small">
        The fixed parts of each PIN. A code set for the whole LGU applies to every barangay without its own. PIN Assignment adds the
        section and the next parcel number.
      </div>
    </div>
  </div>
  <div class="wrap">
    <p v-if="!segments.length" class="mute">Your PIN format has no fixed segments besides section and parcel.</p>
    <template v-else>
      <table>
        <thead>
          <tr><th>Barangay</th><th v-for="s in segments" :key="s.key">{{ LABELS[s.key] }} <span class="mute">({{ s.length }})</span></th></tr>
        </thead>
        <tbody>
          <tr class="all">
            <td><b>Whole LGU</b></td>
            <td v-for="s in segments" :key="s.key">
              <input v-model.trim="shared[s.key]" class="mono code" inputmode="numeric" :maxlength="s.length" :aria-label="`${LABELS[s.key]} code for the whole LGU`" />
            </td>
          </tr>
          <tr v-for="b in brgys.data.value ?? []" :key="b.id">
            <td>{{ b.name }}</td>
            <td v-for="s in segments" :key="s.key">
              <input
                v-if="own[b.id]"
                v-model.trim="own[b.id]![s.key]"
                class="mono code"
                inputmode="numeric"
                :maxlength="s.length"
                :placeholder="shared[s.key] ?? ''"
                :aria-label="`${LABELS[s.key]} code for ${b.name}`"
                :aria-invalid="!own[b.id]![s.key] && !shared[s.key]"
              />
            </td>
          </tr>
        </tbody>
      </table>
      <div class="note">
        <span>ⓘ</span>
        <span>
          <template v-if="missing">{{ missing }} {{ missing === 1 ? 'barangay is' : 'barangays are' }} missing a code, so PINs cannot be made there yet. </template>
          After importing old records, a developer can fill these in from existing PINs with <span class="mono">php artisan pins:learn-codes</span>.
        </span>
      </div>
    </template>
  </div>
  <SettingsActions :dirty="dirty" :busy="busy" :errors="errors" @save="save" @discard="reset" />
</template>

<style scoped>
.wrap { padding: 0 20px 16px; display: grid; gap: 12px; }
.code { width: 80px; }
.code[aria-invalid='true'] { border-color: #FDA29B; }
tr.all td { background: var(--soft); }
</style>
