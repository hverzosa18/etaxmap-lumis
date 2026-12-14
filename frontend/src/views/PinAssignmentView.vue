<script setup lang="ts">
import { computed, ref } from 'vue'
import { useQuery } from '@tanstack/vue-query'
import { useRoute, useRouter } from 'vue-router'
import PendingPins from '@/components/pins/PendingPins.vue'
import PinRequests from '@/components/pins/PinRequests.vue'
import RetiredPins from '@/components/pins/RetiredPins.vue'
import SectionList from '@/components/pins/SectionList.vue'
import { useLgu } from '@/composables/useLgu'
import { fetchPinRequests } from '@/lib/parcels'

/** PIN assignment (plan Days 38-40). */
const route = useRoute()
const router = useRouter()
const { lgu } = useLgu()

const TABS = [
  { key: 'pending', label: 'Needs a PIN', component: PendingPins },
  { key: 'requests', label: 'Requests', component: PinRequests },
  { key: 'retired', label: 'Retired PINs', component: RetiredPins },
  { key: 'sections', label: 'Sections', component: SectionList },
] as const
const tab = ref<(typeof TABS)[number]['key']>(TABS.some((t) => t.key === route.query.tab) ? (route.query.tab as 'pending') : 'pending')
function pick(key: (typeof TABS)[number]['key']) {
  tab.value = key
  router.replace({ query: { ...route.query, tab: key } })
}
const current = computed(() => TABS.find((t) => t.key === tab.value)!.component)

const waiting = useQuery({ queryKey: ['pins', 'requests', 'pending'], queryFn: () => fetchPinRequests('pending') })
const LETTER: Record<string, string> = { province: 'P', municipality: 'M', district: 'D', barangay: 'B', section: 'S', parcel: 'N' }
const template = computed(() => {
  const f = lgu.value?.config.pin_format
  return f ? f.segments.map((s) => LETTER[s.key]!.repeat(s.length)).join(f.separator) : ''
})
</script>

<template>
  <div class="page">
    <div class="ptitle">
      <div>
        <h1>PIN Assignment</h1>
        <div class="mute small">Your LGU's PIN format: <span class="mono">{{ template }}</span></div>
      </div>
    </div>
    <div class="card">
      <div class="tabs" role="tablist">
        <button
          v-for="t in TABS"
          :key="t.key"
          role="tab"
          :aria-selected="tab === t.key"
          :class="{ on: tab === t.key }"
          @click="pick(t.key)"
        >
          {{ t.label }}<span v-if="t.key === 'requests' && waiting.data.value?.length" class="count">{{ waiting.data.value.length }}</span>
        </button>
      </div>
      <component :is="current" />
    </div>
  </div>
</template>

<style scoped>
.tabs { display: flex; padding: 0 10px; border-bottom: 1px solid var(--line); overflow-x: auto; }
.tabs button { flex: none; border: 0; background: none; padding: 14px 14px 12px; font-size: 14px; font-weight: 600; color: var(--mute); border-bottom: 3px solid transparent; cursor: pointer; white-space: nowrap; display: flex; gap: 6px; align-items: center; }
.tabs button.on { color: var(--head); border-bottom-color: var(--navy); }
.count { background: var(--navy); color: #fff; border-radius: 10px; padding: 1px 7px; font-size: 11px; }
</style>
