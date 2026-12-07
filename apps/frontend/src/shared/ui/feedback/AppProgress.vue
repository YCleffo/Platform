<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
  defineProps<{
    label: string;
    labelledBy?: string;
    value?: number | null;
    max?: number;
    indeterminate?: boolean;
    variant?: 'accent' | 'success' | 'warning' | 'danger';
    size?: 's' | 'm';
  }>(),
  {
    labelledBy: undefined,
    value: null,
    max: 100,
    indeterminate: false,
    variant: 'accent',
    size: 'm',
  },
);

const percent = computed(() => {
  if (props.indeterminate || props.value === null) return null;
  const max = props.max > 0 ? props.max : 100;
  return Math.max(0, Math.min(100, (props.value / max) * 100));
});
</script>

<template>
  <div
    class="app-progress"
    :class="[`app-progress--${size}`, `app-progress--${variant}`]"
    role="progressbar"
    :aria-label="labelledBy ? undefined : label"
    :aria-labelledby="labelledBy"
    aria-valuemin="0"
    :aria-valuemax="max"
    :aria-valuenow="percent === null ? undefined : Math.round(percent)"
  >
    <span
      class="app-progress__bar"
      :class="{ 'app-progress__bar--indeterminate': percent === null }"
      :style="percent === null ? undefined : { width: `${percent}%` }"
    />
  </div>
</template>

<style scoped>
.app-progress {
  width: 100%;
  overflow: hidden;
  border-radius: var(--radius-badge-pill);
  background: var(--surface-2);
}

.app-progress--s {
  height: 4px;
}

.app-progress--m {
  height: 6px;
}

.app-progress__bar {
  display: block;
  height: 100%;
  border-radius: inherit;
  background: var(--accent);
  transition:
    width var(--motion-control-duration) var(--motion-ease),
    var(--theme-transition);
}

.app-progress--success .app-progress__bar {
  background: var(--success);
}

.app-progress--warning .app-progress__bar {
  background: var(--warning);
}

.app-progress--danger .app-progress__bar {
  background: var(--danger);
}

.app-progress__bar--indeterminate {
  width: 40%;
  animation: app-progress-indeterminate var(--motion-spinner-duration) var(--motion-linear) infinite;
}

@keyframes app-progress-indeterminate {
  from {
    transform: translateX(-110%);
  }

  to {
    transform: translateX(260%);
  }
}

@media (prefers-reduced-motion: reduce) {
  .app-progress__bar--indeterminate {
    width: 100%;
    animation: none;
    opacity: 0.55;
  }
}
</style>
