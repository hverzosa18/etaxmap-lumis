<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import SettingsActions from './SettingsActions.vue'
import { useLgu } from '@/composables/useLgu'
import { errorMessages } from '@/lib/api'
import { useToastStore } from '@/stores/toast'

const toast = useToastStore()
const { lgu, saveProfile, uploadLogo, deleteLogo } = useLgu()

const draft = ref({ office_name: '', income_class: '' })
const reset = () => {
  draft.value = { office_name: lgu.value?.office_name ?? '', income_class: lgu.value?.income_class ?? '' }
}
watch(lgu, reset, { immediate: true })
const dirty = computed(
  () => draft.value.office_name !== (lgu.value?.office_name ?? '') || draft.value.income_class !== (lgu.value?.income_class ?? ''),
)
const errors = ref<string[]>([])

async function save() {
  errors.value = []
  try {
    await saveProfile.mutateAsync({ office_name: draft.value.office_name || null, income_class: draft.value.income_class || null })
    toast.show('LGU profile saved')
  } catch (e) {
    errors.value = errorMessages(e)
  }
}

const fileInput = ref<HTMLInputElement>()
async function onLogo(e: Event) {
  const file = (e.target as HTMLInputElement).files?.[0]
  if (!file) return
  errors.value = []
  try {
    await uploadLogo.mutateAsync(file)
    toast.show('Logo uploaded')
  } catch (err) {
    errors.value = errorMessages(err)
  } finally {
    if (fileInput.value) fileInput.value.value = ''
  }
}
async function removeLogo() {
  try {
    await deleteLogo.mutateAsync()
    toast.show('Logo removed')
  } catch (err) {
    errors.value = errorMessages(err)
  }
}
</script>

<template>
  <div class="chead">
    <div>
      <h2>LGU profile</h2>
      <div class="mute small">Name, type, region and PSGC code are set by the platform administrator</div>
    </div>
  </div>
  <div v-if="lgu" class="form">
    <label class="f">LGU name<input :value="lgu.name" readonly /></label>
    <label class="f">Type<input :value="lgu.type" readonly /></label>
    <label class="f">Region<input :value="lgu.region" readonly /></label>
    <label class="f">Province<input :value="lgu.province ?? 'None (independent of a province)'" readonly /></label>
    <label class="f">PSGC code<input :value="lgu.psgc_code" class="mono" readonly /></label>
    <label class="f">Income class<input v-model="draft.income_class" placeholder="e.g. 1st" maxlength="20" /></label>
    <label class="f wide">Assessor's office<input v-model="draft.office_name" placeholder="e.g. Office of the City Assessor" maxlength="255" /></label>
    <div class="f wide logo">
      <span>Logo / official seal</span>
      <div class="lrow">
        <img v-if="lgu.logo_url" :src="lgu.logo_url" alt="Current logo" class="lprev" />
        <div v-else class="lprev empty-logo">No logo</div>
        <div class="lbtns">
          <input ref="fileInput" type="file" accept="image/png,image/jpeg" hidden @change="onLogo" />
          <button class="btn" :disabled="uploadLogo.isPending.value" @click="fileInput?.click()">
            {{ uploadLogo.isPending.value ? 'Uploading…' : lgu.logo_url ? 'Replace logo' : 'Upload logo' }}
          </button>
          <button v-if="lgu.logo_url" class="btn d" :disabled="deleteLogo.isPending.value" @click="removeLogo">Remove</button>
          <span class="mute small">PNG or JPEG, square, at least 64 × 64 px, up to 2 MB</span>
        </div>
      </div>
    </div>
  </div>
  <SettingsActions :dirty="dirty" :busy="saveProfile.isPending.value" :errors="errors" @save="save" @discard="reset" />
</template>

<style scoped>
input[readonly] { background: var(--soft); color: var(--mute); }
.wide { grid-column: 1 / -1; }
.logo > span { font-weight: 600; font-size: 13px; }
.lrow { display: flex; gap: 16px; align-items: center; margin-top: 6px; }
.lprev { width: 72px; height: 72px; border-radius: 50%; object-fit: cover; border: 1px solid var(--line); background: #fff; }
.empty-logo { display: grid; place-items: center; font-size: 11px; color: var(--mute); background: var(--soft); }
.lbtns { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
</style>
