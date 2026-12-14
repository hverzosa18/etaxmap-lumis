<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue'
import type { MultiPolygon, Polygon, Position } from 'geojson'
import type { MapTools } from '@/composables/useMapTools'
import { formatArea, polygonArea } from '@/lib/geometry'
import { cornerCount, onEdgesOf, simplifyShape } from '@/lib/simplify'

type Shape = Polygon | MultiPolygon

/**
 * Removes the corners of the shape being edited that barely change it, within a chosen
 * tolerance. Corners on the edges of `neighbours` stay, so shared edges still match. Undo
 * brings the corners back.
 */
const props = defineProps<{ tools: MapTools; neighbours?: Shape[] }>()

const TOLERANCES = [0.25, 0.5, 1, 2, 5] as const
const KEY = 'taxmap.simplify'
const saved = Number(localStorage.getItem(KEY))
const tolerance = ref<number>(TOLERANCES.includes(saved as (typeof TOLERANCES)[number]) ? saved : 0.5)
watch(tolerance, (t) => localStorage.setItem(KEY, String(t)))

const shape = computed(() => props.tools.shape.value)
const corners = computed(() => (shape.value ? cornerCount(shape.value) : 0))
const message = ref('')
/** The shape this control made, so the message stays until the shape is changed some other way. */
const made = shallowRef<Shape | null>(null)
watch(shape, (s) => {
  if (s !== made.value) message.value = ''
})

function bbox(s: Shape): [number, number, number, number] {
  const box: [number, number, number, number] = [Infinity, Infinity, -Infinity, -Infinity]
  const add = (p: Position) => {
    box[0] = Math.min(box[0], p[0]!)
    box[1] = Math.min(box[1], p[1]!)
    box[2] = Math.max(box[2], p[0]!)
    box[3] = Math.max(box[3], p[1]!)
  }
  const polys = s.type === 'Polygon' ? [s.coordinates] : s.coordinates
  for (const rings of polys) for (const r of rings) r.forEach(add)
  return box
}

function simplify() {
  const s = shape.value
  if (!s) return
  // Only neighbours near the shape matter for keeping corners.
  const [w, so, e, n] = bbox(s)
  const pad = 0.0002
  const near = (props.neighbours ?? []).filter((o) => {
    const [ow, os, oe, on] = bbox(o)
    return ow <= e + pad && oe >= w - pad && os <= n + pad && on >= so - pad
  })
  const out = simplifyShape(s, tolerance.value, near.length ? onEdgesOf(near, 0.3) : undefined)
  const removed = cornerCount(s) - cornerCount(out)
  if (!removed) {
    message.value = `No corners lie within ${tolerance.value} m of the outline.`
    return
  }
  const change = polygonArea(out) - polygonArea(s)
  made.value = out
  props.tools.load(out)
  message.value = `Removed ${removed} of ${cornerCount(s)} corners. Area ${change >= 0 ? '+' : '−'}${formatArea(Math.abs(change))}.`
}
</script>

<template>
  <div class="simp">
    <div class="row">
      <button class="btn" :disabled="corners <= 3" @click="simplify">Simplify corners</button>
      <label class="tol">
        within
        <select v-model.number="tolerance" aria-label="Simplify tolerance">
          <option v-for="t in TOLERANCES" :key="t" :value="t">{{ t }} m</option>
        </select>
      </label>
      <span class="mute small">{{ corners }} corners</span>
    </div>
    <p v-if="message" class="small" role="status">{{ message }} <template v-if="tools.canUndo.value">Undo brings them back.</template></p>
  </div>
</template>

<style scoped>
.simp { display: grid; gap: 4px; }
.row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.tol { display: flex; align-items: center; gap: 4px; font-size: 12px; }
p { margin: 0; line-height: 1.4; }
</style>
