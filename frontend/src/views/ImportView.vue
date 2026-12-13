<script setup lang="ts">
import PlannedModule from '@/components/PlannedModule.vue'

const steps = [
  { day: 'Day 41', text: 'Upload → background job → staging table → validation report → commit; job status screen' },
  { day: 'Day 42', text: 'Shapefile and GeoJSON with column mapping; reproject PRS92 and Luzon 1911 via ogr2ogr' },
  { day: 'Day 43', text: 'DXF / CAD: closed polylines become polygons; choose CAD layers' },
  { day: 'Day 44', text: 'Excel / CSV attribute import joined to parcels by PIN or lot no.' },
  { day: 'Day 45', text: 'Run the pilot LGU’s real files through every importer' },
]
</script>

<template>
  <PlannedModule
    title="Import data"
    subtitle="Shapefile, GeoJSON, DXF/CAD, Excel or CSV · runs as a background job, nothing is saved until you commit"
    phase="Phase 2 · Week 8"
    :steps="steps"
  />
</template>
