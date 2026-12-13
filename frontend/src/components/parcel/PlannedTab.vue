<script setup lang="ts">
/** A parcel tab whose module comes later in the plan. */
defineProps<{ title: string; when: string }>()
</script>

<template>
  <div class="empty">
    <b class="ink">{{ title }}</b>
    <span>{{ when }}</span>
  </div>
</template>

<style scoped>
.empty { padding: 40px 12px; }
.ink { color: var(--ink); }
</style>
