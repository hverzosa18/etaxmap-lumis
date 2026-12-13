<script setup lang="ts">
import PlannedModule from '@/components/PlannedModule.vue'

const steps = [
  { day: 'Day 38', text: 'PIN generator from the LGU template, per-section counter locked with lockForUpdate()' },
  { day: 'Day 39', text: 'Tax map sections inside each barangay: model, drawing, layer' },
  { day: 'Day 40', text: 'Auto-suggest next PIN; manual override needs Assessor approval; retire PINs on split/merge' },
]
</script>

<template>
  <PlannedModule
    title="PIN assignment"
    subtitle="Template from LGU settings: Province · Municipality · Barangay · Section · Parcel"
    phase="Phase 2 · Week 7"
    :steps="steps"
  />
</template>
