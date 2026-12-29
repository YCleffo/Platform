<script setup lang="ts">
withDefaults(
  defineProps<{
    density?: 'compact' | 'regular' | 'wide';
    as?: 'div' | 'section';
  }>(),
  { density: 'regular', as: 'div' },
);
</script>

<template>
  <component
    :is="as"
    class="app-metric-grid"
    :class="`app-metric-grid--${density}`"
  >
    <slot />
  </component>
</template>

<style scoped>
.app-metric-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
  gap: var(--gap-m);
  min-inline-size: 0;
}
.app-metric-grid--compact {
  display: flex;
  flex-wrap: wrap;
  container-type: inline-size;
  gap: var(--space-12);
}
.app-metric-grid--compact > :slotted(*) {
  flex: 1 1 calc((100% - var(--space-12)) / 2);
  min-inline-size: min-content;
  max-inline-size: 100%;
}
@container (min-width: 30rem) {
  .app-metric-grid--compact > :slotted(*) {
    flex-basis: calc((100% - 2 * var(--space-12)) / 3);
  }
}
@container (min-width: 49rem) {
  .app-metric-grid--compact > :slotted(*) {
    flex-basis: calc((100% - 4 * var(--space-12)) / 5);
  }
}
.app-metric-grid--wide {
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
}
</style>
