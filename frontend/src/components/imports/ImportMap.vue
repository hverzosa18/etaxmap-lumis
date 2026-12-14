<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import L from 'leaflet'
import type { ImportMap } from '@/lib/imports'

/** The file's shapes over the street map, coloured by their check result (plan Day 42). */
const props = defineProps<{ data: ImportMap | null }>()
const emit = defineEmits<{ pick: [rowNo: number] }>()

const COLORS: Record<string, string> = { ok: '#039855', warning: '#DC6803', error: '#D92D20', skipped: '#98A2B3' }
const el = ref<HTMLElement | null>(null)
let map: L.Map | undefined
const layer = L.layerGroup()

function draw() {
  layer.clearLayers()
  if (!map || !props.data?.features.length) return
  const shapes = L.geoJSON(props.data, {
    style: (f) => {
      const c = COLORS[f?.properties.level ?? ''] ?? '#1F5FAD'
      return { color: c, weight: 1.5, fillColor: c, fillOpacity: 0.3 }
    },
    onEachFeature: (f, l) => {
      l.bindTooltip(`Row ${f.properties.row_no}`, { sticky: true })
      l.on('click', () => emit('pick', f.properties.row_no))
    },
  })
  layer.addLayer(shapes)
  map.fitBounds(shapes.getBounds(), { padding: [16, 16], maxZoom: 19 })
}

onMounted(() => {
  map = L.map(el.value!, { maxZoom: 21, preferCanvas: true })
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 21, maxNativeZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(map)
  layer.addTo(map)
  map.setView([14.6, 121.03], 14)
  draw()
})
onBeforeUnmount(() => map?.remove())
watch(() => props.data, draw)
</script>

<template>
  <div class="wrap">
    <div ref="el" class="map" aria-label="Shapes in the file" />
    <div class="legend small">
      <span v-for="(c, k) in COLORS" :key="k"><i :style="{ background: c }" />{{ k === 'ok' ? 'OK' : k[0]!.toUpperCase() + k.slice(1) }}</span>
      <span v-if="data?.truncated" class="mute">Showing the first 5,000 shapes</span>
    </div>
  </div>
</template>

<style scoped>
.wrap { display: grid; gap: 6px; }
.map { height: 340px; border: 1px solid var(--line); border-radius: 6px; }
.legend { display: flex; gap: 14px; flex-wrap: wrap; align-items: center; }
.legend span { display: flex; gap: 6px; align-items: center; }
.legend i { width: 12px; height: 10px; border-radius: 2px; opacity: 0.7; }
</style>
