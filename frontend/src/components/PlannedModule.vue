<script setup lang="ts">
import StatusBadge from '@/components/StatusBadge.vue'

defineProps<{
  title: string
  subtitle: string
  phase: string
  /** Steps from the development plan, shown as a checklist preview. */
  steps: Array<{ day: string; text: string }>
}>()
</script>

<template>
  <div class="page">
    <div class="ptitle">
      <div>
        <h1>{{ title }}</h1>
        <div class="mute small">{{ subtitle }}</div>
      </div>
      <StatusBadge tone="info">{{ phase }}</StatusBadge>
    </div>
    <div class="card">
      <div class="chead">
        <div>
          <h2>Coming in {{ phase }}</h2>
          <div class="mute small">This module is planned; the screen design is in the prototype.</div>
        </div>
      </div>
      <ul class="steps">
        <li v-for="s in steps" :key="s.day"><b>{{ s.day }}</b><span>{{ s.text }}</span></li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
.steps { list-style: none; margin: 0; padding: 0 18px 18px; display: grid; gap: 10px; }
.steps li { display: grid; grid-template-columns: 90px 1fr; gap: 12px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 6px; font-size: 14px; }
.steps b { color: var(--head); }
</style>
