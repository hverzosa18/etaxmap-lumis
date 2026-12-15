<script setup lang="ts">
import { computed, ref, type Component } from 'vue'
import BarangaySettings from '@/components/settings/BarangaySettings.vue'
import ClassificationSettings from '@/components/settings/ClassificationSettings.vue'
import MapColorSettings from '@/components/settings/MapColorSettings.vue'
import PinFormatSettings from '@/components/settings/PinFormatSettings.vue'
import PinCodeSettings from '@/components/settings/PinCodeSettings.vue'
import ProfileSettings from '@/components/settings/ProfileSettings.vue'
import TaxRateSettings from '@/components/settings/TaxRateSettings.vue'
import UserSettings from '@/components/settings/UserSettings.vue'
import IntegrationSettings from '@/components/settings/IntegrationSettings.vue'
import { useLgu } from '@/composables/useLgu'
import { useSessionStore } from '@/stores/session'

const session = useSessionStore()
const { isLoading, isError } = useLgu()

const SECTIONS: Array<{ name: string; component: Component; permission?: string }> = [
  { name: 'LGU profile', component: ProfileSettings },
  { name: 'PIN format', component: PinFormatSettings },
  { name: 'PIN codes', component: PinCodeSettings },
  { name: 'Classification codes', component: ClassificationSettings },
  { name: 'Map colours', component: MapColorSettings },
  { name: 'Tax rates', component: TaxRateSettings },
  { name: 'Users & roles', component: UserSettings, permission: 'users.manage' },
  { name: 'Barangays', component: BarangaySettings },
  { name: 'Integrations', component: IntegrationSettings, permission: 'lgu.settings.manage' },
]
const visible = computed(() => SECTIONS.filter((s) => !s.permission || session.can(s.permission)))
const section = ref(SECTIONS[0]!.name)
const current = computed(() => visible.value.find((s) => s.name === section.value) ?? visible.value[0]!)
</script>

<template>
  <div class="page">
    <div class="ptitle">
      <div>
        <h1>LGU settings</h1>
        <div class="mute small">{{ session.lguName }} · changes apply to this LGU only and are written to the audit log</div>
      </div>
    </div>
    <div class="sgrid">
      <div class="card snav">
        <button v-for="s in visible" :key="s.name" :class="{ on: s.name === current.name }" @click="section = s.name">{{ s.name }}</button>
      </div>
      <div class="card">
        <div v-if="isLoading" class="empty">Loading settings…</div>
        <div v-else-if="isError" class="empty">The settings could not be loaded. Check your connection and try again.</div>
        <component :is="current.component" v-else :key="current.name" />
      </div>
    </div>
  </div>
</template>

<style scoped>
.sgrid { display: grid; grid-template-columns: 240px minmax(0, 1fr); gap: 20px; }
.snav { padding: 8px; display: grid; gap: 2px; align-self: start; }
.snav button { text-align: left; border: 0; background: none; padding: 10px 12px; border-radius: 6px; font-weight: 500; cursor: pointer; min-height: 42px; }
.snav button.on { background: var(--blueBg); color: var(--head); font-weight: 600; }
@media (max-width: 860px) { .sgrid { grid-template-columns: 1fr; } }
</style>
