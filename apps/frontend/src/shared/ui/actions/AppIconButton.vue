<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import AppButton from './AppButton.vue';

interface Props {
  label: string;
  variant?: 'ghost' | 'secondary' | 'soft';
  size?: 'xs' | 's' | 'm' | 'l';
  round?: boolean;
  disabled?: boolean;
  to?: RouteLocationRaw;
  href?: string;
  target?: string;
  rel?: string;
  tooltip?: boolean;
}

withDefaults(defineProps<Props>(), {
  variant: 'ghost',
  size: 'm',
  round: false,
  disabled: false,
  to: undefined,
  href: undefined,
  target: undefined,
  rel: undefined,
  tooltip: true,
});
</script>

<template>
  <AppButton
    icon-only
    :size="size"
    :variant="variant"
    :label="label"
    :tooltip="tooltip"
    :disabled="disabled"
    :to="to"
    :href="href"
    :target="target"
    :rel="rel"
    class="app-icon-button"
    :class="[
      `app-icon-button--${variant}`,
      `app-icon-button--${size}`,
      { 'app-icon-button--round': round },
    ]"
  >
    <slot />
  </AppButton>
</template>

<style scoped>
.app-icon-button.app-icon-button--round {
  border-radius: var(--radius-circle);
}
</style>
