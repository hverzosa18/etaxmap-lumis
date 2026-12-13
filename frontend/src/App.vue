<script setup lang="ts">
import { computed } from 'vue'
import { RouterView, useRoute } from 'vue-router'
import AppHeader from '@/components/AppHeader.vue'
import AppToast from '@/components/AppToast.vue'

const route = useRoute()
const showChrome = computed(() => !route.meta.public)
</script>

<template>
  <AppHeader v-if="showChrome" />
  <RouterView />
  <AppToast />
</template>
