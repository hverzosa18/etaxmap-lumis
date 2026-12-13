<script setup lang="ts">
export type Tone = 'ok' | 'warn' | 'bad' | 'info' | 'neutral'

withDefaults(defineProps<{ tone?: Tone }>(), { tone: 'neutral' })
</script>

<template>
  <span class="b" :class="tone"><slot /></span>
</template>

<style scoped>
.b {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 2px 10px;
  border-radius: 99px;
  font-size: 12px;
  font-weight: 600;
  white-space: nowrap;
  background: var(--soft);
  color: var(--mute);
}
.b::before {
  content: '';
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}
.b.ok { background: var(--greenBg); color: var(--green); }
.b.warn { background: var(--amberBg); color: var(--amber); }
.b.bad { background: var(--redBg); color: var(--red); }
.b.info { background: var(--blueBg); color: var(--blue); }
</style>
