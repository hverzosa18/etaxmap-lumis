<script setup lang="ts">
import { ref } from 'vue'
import type { MapTools } from '@/composables/useMapTools'

/** Distances and areas on the map, nothing saved (plan Day 35). */
const props = defineProps<{ tools: MapTools }>()
const kind = ref<'Line' | 'Polygon'>('Line')
function pick(k: 'Line' | 'Polygon') {
  kind.value = k
  props.tools.startMeasure(k)
}
</script>

<template>
  <section class="card" aria-label="Measure">
    <header><b>Measure</b><button class="x" aria-label="Stop measuring" @click="tools.stop()">×</button></header>
    <div class="seg" role="group" aria-label="What to measure">
      <button :class="{ on: kind === 'Line' }" :aria-pressed="kind === 'Line'" @click="pick('Line')">Distance</button>
      <button :class="{ on: kind === 'Polygon' }" :aria-pressed="kind === 'Polygon'" @click="pick('Polygon')">Area</button>
    </div>
    <p class="mute small">
      Click to place points; {{ kind === 'Line' ? 'click the last point again' : 'click the first point' }} to finish. Points snap to
      parcels while snapping is on.
    </p>
    <p v-if="tools.live.value" class="small" aria-live="polite"><b>{{ tools.live.value }}</b></p>
    <ol v-if="tools.measurements.value.length" class="small">
      <li v-for="(m, i) in tools.measurements.value" :key="i">{{ m.kind === 'distance' ? 'Distance' : 'Area' }}: {{ m.text }}</li>
    </ol>
    <div class="acts">
      <button class="btn" :disabled="!tools.measurements.value.length" @click="tools.clearMeasurements()">Clear</button>
    </div>
  </section>
</template>

<style scoped>
@import './card.css';
ol { margin: 0; padding-left: 18px; display: grid; gap: 2px; }
.seg { display: flex; background: var(--soft); border-radius: 6px; padding: 3px; }
.seg button { flex: 1; border: 0; background: none; padding: 6px; border-radius: 4px; font-size: 12px; font-weight: 600; color: var(--mute); cursor: pointer; }
.seg button.on { background: var(--card); color: var(--head); box-shadow: 0 1px 2px #0002; }
</style>
