<script setup lang="ts">
import { vTooltip } from './tooltip';

defineProps<{ content: string; disabled?: boolean }>();
</script>

<template>
  <span
    v-tooltip.right="!disabled && content"
    class="app-tooltip"
  >
    <slot />
  </span>
</template>

<style scoped>
.app-tooltip {
  display: block;
  min-width: 0;
}
</style>
