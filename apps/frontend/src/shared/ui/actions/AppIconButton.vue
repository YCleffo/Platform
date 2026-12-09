<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink, type RouteLocationRaw } from 'vue-router';
import { vTooltip } from '@/shared/ui/overlays/tooltip';

interface Props {
  label: string;
  variant?: 'ghost' | 'secondary' | 'soft';
  size?: 's' | 'm' | 'l';
  round?: boolean;
  disabled?: boolean;
  to?: RouteLocationRaw;
  href?: string;
  target?: string;
  rel?: string;
}

const props = withDefaults(defineProps<Props>(), {
  variant: 'ghost',
  size: 'm',
  round: false,
  disabled: false,
  to: undefined,
  href: undefined,
  target: undefined,
  rel: undefined,
});

const emit = defineEmits<{
  click: [event: MouseEvent];
}>();

const rootTag = computed(() => {
  if (props.to !== undefined) return RouterLink;
  if (props.href !== undefined) return 'a';
  return 'button';
});
const isLink = computed(() => rootTag.value !== 'button');
const rootAttrs = computed(() => {
  if (props.to !== undefined) return { to: props.to };
  if (props.href !== undefined) {
    return { href: props.href, target: props.target, rel: props.rel };
  }
  return {};
});

function onClick(event: MouseEvent): void {
  if (isLink.value && props.disabled) {
    event.preventDefault();
    event.stopImmediatePropagation();
    return;
  }
  emit('click', event);
}
</script>

<template>
  <component
    :is="rootTag"
    v-tooltip="true"
    v-bind="rootAttrs"
    :type="isLink ? undefined : 'button'"
    class="app-icon-button"
    :class="[
      `app-icon-button--${variant}`,
      `app-icon-button--${size}`,
      { 'app-icon-button--round': round },
    ]"
    :aria-label="label"
    :disabled="isLink ? undefined : disabled"
    :aria-disabled="isLink && disabled ? 'true' : undefined"
    :tabindex="isLink && disabled ? -1 : undefined"
    @click="onClick"
  >
    <slot />
  </component>
</template>

<style scoped>
.app-icon-button {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  border-radius: var(--radius-control-m);
  border: 1px solid transparent;
  cursor: pointer;
  color: var(--text-2);
  text-decoration: none;
  transition: var(--theme-transition);
}

.app-icon-button--s {
  width: var(--control-h-s);
  height: var(--control-h-s);
}

.app-icon-button--round {
  border-radius: var(--radius-circle);
}

.app-icon-button--m {
  width: var(--action-height-m);
  height: var(--action-height-m);
}

.app-icon-button--l {
  width: var(--action-height-l);
  height: var(--action-height-l);
}

.app-icon-button--ghost {
  background: transparent;
  transition: var(--theme-transition);
}

.app-icon-button--ghost:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--surface-hover);
  color: var(--text-1);
  transition: var(--theme-transition);
}

.app-icon-button--secondary {
  background: var(--surface);
  border-color: var(--border);
  transition: var(--theme-transition);
}

.app-icon-button--soft {
  background: var(--surface-2);
}

.app-icon-button--secondary:hover:not(:disabled):not([aria-disabled='true']),
.app-icon-button--soft:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--surface-hover);
  color: var(--text-1);
  transition: var(--theme-transition);
}

.app-icon-button:disabled,
.app-icon-button[aria-disabled='true'] {
  cursor: not-allowed;
  opacity: 0.55;
}

.app-icon-button:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}
</style>
