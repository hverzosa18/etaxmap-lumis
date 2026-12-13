<script setup lang="ts">
import { useToastStore } from '@/stores/toast'

const toast = useToastStore()
</script>

<template>
  <div v-if="toast.message" class="toast" role="status">{{ toast.message }}</div>
</template>

<style scoped>
.toast {
  position: fixed;
  left: 50%;
  bottom: 24px;
  transform: translateX(-50%);
  background: var(--navyD);
  color: #fff;
  padding: 12px 18px;
  border-radius: 8px;
  font-size: 14px;
  z-index: 2000;
  box-shadow: 0 8px 24px #0004;
  border-left: 4px solid var(--gold);
  max-width: calc(100% - 32px);
}
</style>
