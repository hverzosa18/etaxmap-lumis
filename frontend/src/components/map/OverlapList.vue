<script setup lang="ts">
import { formatArea } from '@/lib/geometry'
import type { Overlaps } from '@/lib/parcels'

/** The parcels a shape overlaps, largest overlap first (plan Day 34). */
defineProps<{ overlaps: Overlaps | null | undefined; checking?: boolean; toleranceSqm?: number }>()
</script>

<template>
  <div v-if="overlaps?.features.length" class="ovl" role="alert">
    <b>Overlaps {{ overlaps.features.length }} {{ overlaps.features.length === 1 ? 'parcel' : 'parcels' }}</b>
    <span class="mute small">Shown in red on the map. Snap to the neighbour's edge, or save anyway if the overlap is real.</span>
    <ul>
      <li v-for="f in overlaps.features.slice(0, 5)" :key="f.properties.parcel_id">
        <span class="mono">{{ f.properties.pin ?? 'Draft, no PIN' }}</span><span>{{ formatArea(f.properties.overlap_sqm) }}</span>
      </li>
      <li v-if="overlaps.features.length > 5" class="mute">and {{ overlaps.features.length - 5 }} more</li>
    </ul>
  </div>
  <div v-else class="mute small">
    {{ checking ? 'Checking for overlaps…' : `No overlaps${toleranceSqm ? ` over ${toleranceSqm} m²` : ''} with other parcels` }}
  </div>
</template>

<style scoped>
.ovl { display: grid; gap: 4px; border: 1px solid #FDA29B; background: #FEF3F2; border-radius: 6px; padding: 8px 10px; color: #912018; }
ul { margin: 2px 0 0; padding: 0; list-style: none; display: grid; gap: 2px; font-size: 12px; }
li { display: flex; justify-content: space-between; gap: 10px; }
</style>
