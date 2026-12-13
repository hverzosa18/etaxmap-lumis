<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import SettingsActions from './SettingsActions.vue'
import { useLgu } from '@/composables/useLgu'
import { plainCopy } from '@/lib/copy'
import { errorMessages, type LguConfig } from '@/lib/api'
import { useToastStore } from '@/stores/toast'

const toast = useToastStore()
const { lgu, saveConfig } = useLgu()
const draft = ref<LguConfig['classifications']>([])
const reset = () => lgu.value && (draft.value = plainCopy(lgu.value.config.classifications))
watch(lgu, reset, { immediate: true })
const dirty = computed(() => !!lgu.value && JSON.stringify(draft.value) !== JSON.stringify(lgu.value.config.classifications))
const errors = ref<string[]>([])

async function save() {
  if (!lgu.value) return
  errors.value = []
  const classifications = draft.value.map((c) => ({ ...c, code: c.code.trim().toUpperCase(), name: c.name.trim() }))
  try {
    await saveConfig.mutateAsync({ ...lgu.value.config, classifications })
    toast.show('Classification codes saved')
  } catch (e) {
    errors.value = errorMessages(e)
  }
}
</script>

<template>
  <div class="chead">
    <div>
      <h2>Classification codes</h2>
      <div class="mute small">Codes and map colours for property classes. Assessment levels come from your SMV ordinance (Phase 5).</div>
    </div>
    <button class="btn" @click="draft.push({ code: '', name: '', color: '#DDDDDD' })">+ Add class</button>
  </div>
  <div class="scroll">
    <table>
      <thead><tr><th>Code</th><th>Classification</th><th>Map colour</th><th /></tr></thead>
      <tbody>
        <tr v-for="(c, i) in draft" :key="i">
          <td><input v-model="c.code" class="mono code" maxlength="4" placeholder="R" aria-label="Code" /></td>
          <td><input v-model="c.name" maxlength="60" placeholder="Residential" aria-label="Classification name" /></td>
          <td><input v-model="c.color" type="color" class="swatch" :aria-label="`Colour for ${c.name || 'class'}`" /> <span class="mono small mute">{{ c.color }}</span></td>
          <td><button class="btn sm d" :disabled="draft.length === 1" @click="draft.splice(i, 1)">Remove</button></td>
        </tr>
      </tbody>
    </table>
  </div>
  <SettingsActions :dirty="dirty" :busy="saveConfig.isPending.value" :errors="errors" @save="save" @discard="reset" />
</template>

<style scoped>
.code { width: 70px; text-transform: uppercase; }
.swatch { width: 44px; height: 30px; padding: 0; border: 1px solid var(--line); border-radius: 4px; vertical-align: middle; }
.sm { padding: 4px 10px; min-height: 30px; }
</style>
