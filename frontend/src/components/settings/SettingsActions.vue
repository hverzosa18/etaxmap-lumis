<script setup lang="ts">
/** Save / Discard bar with the server's validation messages above it. */
defineProps<{ dirty: boolean; busy?: boolean; errors?: string[] }>()
defineEmits<{ save: []; discard: [] }>()
</script>

<template>
  <div v-if="errors?.length" class="errs" role="alert">
    <b>Not saved:</b>
    <ul>
      <li v-for="e in errors" :key="e">{{ e }}</li>
    </ul>
  </div>
  <div class="iact">
    <span v-if="dirty" class="mute small unsaved">Unsaved changes</span>
    <button class="btn" :disabled="!dirty || busy" @click="$emit('discard')">Discard</button>
    <button class="btn p" :disabled="!dirty || busy" @click="$emit('save')">{{ busy ? 'Saving…' : 'Save changes' }}</button>
  </div>
</template>

<style scoped>
.errs { margin: 0 20px 12px; padding: 10px 12px; border-radius: 6px; background: var(--redBg); color: var(--red); font-size: 13px; }
.errs ul { margin: 4px 0 0; padding-left: 18px; }
.unsaved { margin-right: auto; align-self: center; }
</style>
