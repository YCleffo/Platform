<script setup lang="ts">
import spriteUrl from './sprite.svg?url';

withDefaults(defineProps<{ name: string; size?: number | string }>(), { size: 'var(--icon-l)' });
</script>

<template>
  <svg
    xmlns="http://www.w3.org/2000/svg"
    viewBox="0 0 24 24"
    fill="none"
    :width="size"
    :height="size"
    :class="{ 'app-icon--spinner': name === 'spinner' }"
    aria-hidden="true"
    focusable="false"
  >
    <use :href="`${spriteUrl}#${name}`" />
  </svg>
</template>

<style scoped>
.app-icon--spinner {
  animation: app-icon-spin var(--motion-spinner-duration) var(--motion-linear) infinite;
}

@keyframes app-icon-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>
