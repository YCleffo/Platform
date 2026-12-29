<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';

defineProps<{
  label: string;
  value: string | number | readonly string[];
  description?: string;
  to?: RouteLocationRaw;
  highlight?: boolean;
}>();
</script>

<template>
  <AppCard
    :to="to"
    padding="tight"
    class="app-metric-card"
    :class="{ 'app-metric-card--highlight': highlight }"
  >
    <span class="app-metric-card__label">{{ label }}</span>
    <strong
      v-for="(item, index) in Array.isArray(value) ? value : [value]"
      :key="index"
      class="app-metric-card__value"
    >
      {{ item }}
    </strong>
    <p
      v-if="description"
      class="app-secondary-text"
    >
      {{ description }}
    </p>
    <slot />
  </AppCard>
</template>

<style scoped>
.app-metric-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  min-inline-size: 0;
  overflow-wrap: break-word;
}
.app-metric-card__label {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
}
.app-metric-card__value {
  font-size: var(--type-metric-number-size);
  font-weight: var(--type-metric-number-weight);
  line-height: var(--type-metric-number-line);
  letter-spacing: var(--type-metric-number-tracking);
  font-variant-numeric: tabular-nums;
  overflow-wrap: normal;
}
.app-metric-card--highlight .app-metric-card__value {
  color: var(--accent-text);
}
.app-metric-card p {
  margin: 0;
}
</style>
