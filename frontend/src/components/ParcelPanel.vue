<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import StatusBadge from '@/components/StatusBadge.vue'
import { CLASSIFICATIONS, areaSqm, pad, type Parcel } from '@/data/reference'
import { assessTone, taxTone } from '@/lib/status'
import { useToastStore } from '@/stores/toast'

const props = defineProps<{ parcel: Parcel | null }>()
const toast = useToastStore()

const TABS = ['Info', 'Buildings', 'Business', 'History', 'FAAS/TD', 'Docs'] as const
type Tab = (typeof TABS)[number]
const tab = ref<Tab>('Info')
watch(
  () => props.parcel?.id,
  () => (tab.value = 'Info'),
)

const cls = computed(() => (props.parcel ? CLASSIFICATIONS[props.parcel.cls] : null))
const area = computed(() => (props.parcel ? areaSqm(props.parcel.ring) : 0))
const areaDiff = computed(() =>
  props.parcel?.titledArea ? ((area.value - props.parcel.titledArea) / props.parcel.titledArea) * 100 : null,
)

const info = computed(() => {
  const p = props.parcel
  if (!p || !cls.value) return []
  return [
    ['Tax map section', 'Section ' + pad(p.section, 2)],
    ['Lot / Block', p.lot],
    ['Declared owner', p.owner],
    ['Classification', `${cls.value.name} (${p.cls})`],
    ['Titled area', p.titledArea ? p.titledArea.toFixed(2) + ' m²' : '—'],
  ] as const
})

const PLANNED: Partial<Record<Tab, string>> = {
  Buildings: 'Buildings arrive in Phase 3 (plan Days 56–58).',
  Business: 'Businesses and the BPLS import arrive in Phase 3 (plan Days 66–68).',
  Docs: 'Document uploads arrive in Phase 3 (plan Day 71).',
  'FAAS/TD': 'FAAS and Tax Declarations arrive in Phase 5, computed from your approved SMV schedule.',
}
</script>

<template>
  <aside class="rp">
    <div v-if="!parcel" class="empty">Select a parcel on the map</div>
    <template v-else>
      <div class="ph">
        <div class="row"><span class="sec">PARCEL DETAILS</span><span class="mute small right">{{ parcel.lot }}</span></div>
        <div class="pin">{{ parcel.pin ?? 'No PIN · Draft' }}</div>
        <div class="badges">
          <StatusBadge :tone="assessTone[parcel.assess]">{{ parcel.assess }}</StatusBadge>
          <StatusBadge v-if="parcel.tax !== '—'" :tone="taxTone[parcel.tax]">Tax {{ parcel.tax.toLowerCase() }} · 2026</StatusBadge>
          <StatusBadge>{{ cls?.name }}</StatusBadge>
        </div>
      </div>

      <div class="ptabs scroll" role="tablist">
        <button v-for="t in TABS" :key="t" role="tab" :aria-selected="t === tab" :class="{ on: t === tab }" @click="tab = t">
          {{ t }}{{ t === 'Buildings' && parcel.buildings ? ' ' + parcel.buildings : '' }}
        </button>
      </div>

      <div class="pbody">
        <template v-if="tab === 'Info'">
          <div v-for="[k, v] in info" :key="k" class="kv">
            <span>{{ k }}</span><b>{{ v }}</b>
          </div>
          <div class="kv">
            <span>Mapped area</span>
            <StatusBadge v-if="areaDiff !== null" :tone="Math.abs(areaDiff) > 5 ? 'warn' : 'ok'">
              {{ areaDiff >= 0 ? '+' : '' }}{{ areaDiff.toFixed(1) }}%
            </StatusBadge>
            <b>{{ area.toFixed(2) }} m²</b>
          </div>
          <div class="kv"><span>Geometry version</span><b>v{{ parcel.version }}</b></div>
          <div class="item bg">
            <b>Geometry</b>
            <span class="mute tiny">Stored in EPSG:4326 · official area computed in UTM 51N (EPSG:32651)</span>
          </div>
        </template>

        <template v-else-if="tab === 'History'">
          <div v-for="(h, i) in parcel.history" :key="i" class="item">
            <b>{{ h.what }}</b><span class="mute">{{ h.who }} · {{ h.when }}</span>
          </div>
        </template>

        <div v-else class="empty">{{ PLANNED[tab] }}</div>
      </div>

      <div class="pfoot">
        <button v-if="parcel.pin" class="btn" @click="tab = 'History'">View history</button>
        <RouterLink v-else class="btn g" to="/pin-assignment">Assign PIN</RouterLink>
        <button class="btn p" @click="toast.show('Parcel editing arrives on plan Day 23')">Edit parcel</button>
      </div>
    </template>
  </aside>
</template>

<style scoped>
.rp { background: var(--card); overflow: auto; border-left: 1px solid var(--line); display: flex; flex-direction: column; }
.ph { padding: 18px 20px 12px; display: grid; gap: 8px; border-bottom: 1px solid var(--line); }
.row { display: flex; align-items: center; }
.right { margin-left: auto; }
.pin { font: 500 21px var(--mono); color: var(--head); }
.badges { display: flex; gap: 6px; flex-wrap: wrap; }
.ptabs { display: flex; padding: 0 10px; border-bottom: 1px solid var(--line); }
.ptabs button {
  border: 0;
  background: none;
  padding: 11px 8px;
  font-size: 12px;
  font-weight: 600;
  color: var(--mute);
  border-bottom: 2px solid transparent;
  cursor: pointer;
  white-space: nowrap;
}
.ptabs button.on { color: var(--head); border-bottom-color: var(--navy); }
.pbody { padding: 6px 20px 16px; flex: 1; overflow: auto; }
.kv { display: flex; gap: 8px; align-items: center; padding: 9px 0; border-bottom: 1px solid var(--line); font-size: 13px; }
.kv span:first-child { color: var(--mute); margin-right: auto; }
.kv b { text-align: right; }
.bg { background: var(--bg); }
.tiny { font-size: 12px; }
.pfoot { display: flex; gap: 10px; padding: 14px 20px; border-top: 1px solid var(--line); }
.pfoot .btn { flex: 1; }
@media (max-width: 1100px) { .rp { border: 0; border-top: 1px solid var(--line); } }
</style>
