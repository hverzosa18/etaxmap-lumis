<script setup lang="ts">
import { computed } from 'vue'
import StatusBadge from '@/components/StatusBadge.vue'
import type { ApiParcel } from '@/lib/parcels'

/** The Info tab: the parcel's identifiers, owner, class and areas. */
const props = defineProps<{ parcel: ApiParcel; className: string }>()

const m2 = (v: number | null) => (v === null ? '—' : `${v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} m²`)
const dash = (v: string | number | null | undefined) => (v === null || v === undefined || v === '' ? '—' : String(v))

const rows = computed(() => {
  const p = props.parcel
  return [
    ['Barangay', p.barangay?.name ?? '—'],
    ['Tax map section', dash(p.section)],
    ['Lot / Block', [p.lot_no, p.block_no].filter(Boolean).join(' / ') || '—'],
    ['Survey no.', dash(p.survey_no)],
    ['Title no.', dash(p.title_no)],
    ['Declared owner', p.owner?.name ?? '—'],
    ['Classification', p.classification === null ? props.className : `${props.className} (${p.classification})`],
    ['Titled area', m2(p.titled_area_sqm)],
  ] as const
})
const mismatch = computed(() => props.parcel.warnings.find((w) => w.code === 'area_mismatch'))
const diff = computed(() => props.parcel.area_difference_percent)
const updated = computed(() =>
  props.parcel.updated_at ? new Date(props.parcel.updated_at).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '—',
)
</script>

<template>
  <div>
    <div v-for="[k, v] in rows" :key="k" class="kv">
      <span>{{ k }}</span><b>{{ v }}</b>
    </div>
    <div class="kv">
      <span>Mapped area</span>
      <StatusBadge v-if="diff !== null" :tone="mismatch ? 'warn' : 'ok'">{{ diff >= 0 ? '+' : '' }}{{ diff.toFixed(1) }}%</StatusBadge>
      <b>{{ parcel.has_geometry ? m2(parcel.area_sqm) : 'Not mapped yet' }}</b>
    </div>
    <div v-if="mismatch" class="item warn" role="note">{{ mismatch.message }}</div>
    <div v-if="parcel.remarks" class="item"><b>Remarks</b><span class="pre">{{ parcel.remarks }}</span></div>
    <div class="kv"><span>Version</span><b>v{{ parcel.version }} · {{ updated }}</b></div>
    <div class="item bg">
      <b>Geometry</b>
      <span class="mute tiny">Stored in EPSG:4326 · area computed on the ellipsoid (geography), in square metres</span>
    </div>
  </div>
</template>

<style scoped>
.kv { display: flex; gap: 8px; align-items: center; padding: 9px 0; border-bottom: 1px solid var(--line); font-size: 13px; }
.kv span:first-child { color: var(--mute); margin-right: auto; }
.kv b { text-align: right; }
.bg { background: var(--bg); }
.warn { background: var(--amberBg); border-color: var(--amberBg); color: var(--amber); }
.pre { white-space: pre-wrap; }
.tiny { font-size: 12px; }
</style>
