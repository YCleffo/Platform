<script setup lang="ts">
import { computed } from 'vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';

const props = withDefaults(
  defineProps<{
    label: string;
    value: number;
    max: number;
    valueText: string;
    description?: string;
    warning?: boolean;
    layout?: 'linear' | 'ring';
  }>(),
  { layout: 'linear' },
);

const percent = computed(() =>
  Number.isFinite(props.value) && Number.isFinite(props.max) && props.max > 0
    ? Math.max(0, Math.min(100, (props.value / props.max) * 100))
    : 0,
);
</script>

<template>
  <div
    class="app-capacity-meter"
    :class="`app-capacity-meter--${layout}`"
  >
    <div
      v-if="layout === 'ring'"
      class="app-capacity-meter__ring"
      :class="{ 'app-capacity-meter__ring--warning': warning }"
      role="meter"
      :aria-label="label"
      aria-valuemin="0"
      aria-valuemax="100"
      :aria-valuenow="percent"
      :aria-valuetext="valueText"
      :style="{ '--capacity-angle': `${percent * 3.6}deg` }"
    >
      <span
        class="app-capacity-meter__arc app-capacity-meter__arc--start"
        aria-hidden="true"
      />
      <span
        class="app-capacity-meter__arc app-capacity-meter__arc--end"
        aria-hidden="true"
      />
      <slot name="icon" />
    </div>
    <div class="app-capacity-meter__reading">
      <div class="app-capacity-meter__head">
        <span>{{ label }}</span>
        <strong>{{ valueText }}</strong>
      </div>
      <AppProgress
        v-if="layout === 'linear'"
        role="meter"
        :label="label"
        :value="percent"
        :aria-valuetext="valueText"
        :variant="warning ? 'warning' : 'accent'"
      />
      <p
        v-if="description"
        class="app-secondary-text"
      >
        {{ description }}
      </p>
      <slot />
    </div>
  </div>
</template>

<style scoped>
@property --capacity-fill {
  syntax: '<angle>';
  inherits: true;
  initial-value: 0deg;
}
.app-capacity-meter {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8) var(--space-12);
  min-inline-size: 0;
}
.app-capacity-meter__reading {
  display: grid;
  flex: 1 1 8rem;
  gap: var(--space-8);
  min-inline-size: 0;
}
.app-capacity-meter__head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-4) var(--space-12);
  overflow-wrap: anywhere;
}
.app-capacity-meter__head strong {
  font-variant-numeric: tabular-nums;
}
.app-capacity-meter--ring .app-capacity-meter__head strong {
  font-size: var(--type-metric-number-size);
  font-weight: var(--type-metric-number-weight);
  line-height: var(--type-metric-number-line);
  letter-spacing: var(--type-metric-number-tracking);
}
.app-capacity-meter__ring {
  --capacity-angle: 0deg;
  --capacity-fill: var(--capacity-angle);
  --capacity-color: var(--accent);
  position: relative;
  display: grid;
  place-items: center;
  flex: none;
  inline-size: var(--space-48);
  aspect-ratio: 1;
  border-radius: var(--radius-circle);
  color: var(--accent-text);
  box-shadow: inset 0 0 0 var(--space-4) var(--border);
  transition:
    --capacity-fill var(--motion-control-duration) var(--motion-ease),
    var(--theme-transition);
}
.app-capacity-meter__ring--warning {
  --capacity-color: var(--warning);
  color: var(--warning-text);
}
.app-capacity-meter__arc,
.app-capacity-meter__arc::before {
  position: absolute;
  inset: 0;
}
.app-capacity-meter__arc::before {
  content: '';
  border: var(--space-4) solid var(--capacity-color);
  border-radius: var(--radius-circle);
  clip-path: inset(0 50% 0 0);
}
.app-capacity-meter__arc--start {
  clip-path: inset(0 0 0 50%);
}
.app-capacity-meter__arc--start::before {
  transform: rotate(min(var(--capacity-fill), 180deg));
}
.app-capacity-meter__arc--end {
  clip-path: inset(0 50% 0 0);
}
.app-capacity-meter__arc--end::before {
  transform: rotate(max(var(--capacity-fill), 180deg));
}
@starting-style {
  .app-capacity-meter__ring {
    --capacity-fill: 0deg;
  }
}
.app-capacity-meter p {
  margin: 0;
}
</style>
