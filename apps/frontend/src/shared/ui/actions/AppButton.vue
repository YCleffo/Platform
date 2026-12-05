<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink, type RouteLocationRaw } from 'vue-router';
import { AppIcon, LoaderCircle } from '@/shared/ui/icons';
import { vTooltip } from '@/shared/ui/overlays/tooltip';

interface Props {
  variant?: 'primary' | 'secondary' | 'soft' | 'ghost' | 'danger';
  size?: 'xs' | 's' | 'm' | 'l';
  type?: 'button' | 'submit' | 'reset';
  loading?: boolean;
  disabled?: boolean;
  block?: boolean;
  icon?: string;
  label?: string;
  tooltip?: boolean;
  to?: RouteLocationRaw;
  href?: string;
  target?: string;
  rel?: string;
}

const props = withDefaults(defineProps<Props>(), {
  variant: 'primary',
  size: 'm',
  type: 'button',
  loading: false,
  disabled: false,
  block: false,
  to: undefined,
  href: undefined,
  target: undefined,
  rel: undefined,
});

const isDisabled = computed(() => props.disabled || props.loading);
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
  if (isLink.value && isDisabled.value) {
    event.preventDefault();
    event.stopImmediatePropagation();
  }
}
</script>

<template>
  <component
    :is="rootTag"
    v-tooltip="Boolean(icon) || tooltip"
    v-bind="rootAttrs"
    :type="isLink ? undefined : type"
    class="app-button"
    :class="[
      `app-button--${variant}`,
      `app-button--${size}`,
      { 'app-button--block': block, 'app-button--icon': icon },
    ]"
    :disabled="isLink ? undefined : isDisabled"
    :aria-disabled="isLink && isDisabled ? 'true' : undefined"
    :tabindex="isLink && isDisabled ? -1 : undefined"
    :aria-label="label"
    :aria-busy="loading ? 'true' : undefined"
    @click.capture="onClick"
  >
    <span class="app-button__content">
      <AppIcon
        v-if="icon"
        :name="icon"
        :size="18"
      />
      <slot v-else />
    </span>
    <span
      v-if="loading"
      class="app-button__loader"
      aria-hidden="true"
    >
      <LoaderCircle :size="18" />
    </span>
  </component>
</template>

<style scoped>
.app-button {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: var(--gap-s);
  width: fit-content;
  max-width: 100%;
  border: 1px solid transparent;
  border-radius: var(--radius-control-m);
  cursor: pointer;
  user-select: none;
  white-space: normal;
  text-align: center;
  text-decoration: none;
  transition: var(--theme-transition);
}

.app-button__content {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: inherit;
  min-width: 0;
  max-width: 100%;
}

.app-button[aria-busy='true'] .app-button__content {
  opacity: 0;
}

.app-button__loader {
  position: absolute;
  inset: 0;
  display: grid;
  place-items: center;
  pointer-events: none;
}

.app-button--xs {
  --app-button-height: calc(var(--control-h-s) - var(--space-4));
  min-height: var(--app-button-height);
  padding: var(--space-4) var(--space-8);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.app-button--s {
  --app-button-height: var(--control-h-s);
  min-height: var(--app-button-height);
  padding: var(--pad-button-s-vertical) var(--pad-button-s-horizontal);
  font-size: var(--type-button-s-size);
  letter-spacing: var(--type-button-s-tracking);
  line-height: var(--type-button-s-line);
  font-weight: var(--type-button-s-weight);
}

.app-button--m {
  --app-button-height: var(--button-height-m);
  min-height: var(--app-button-height);
  padding: var(--pad-button-m-vertical) var(--pad-button-m-horizontal);
  font-size: var(--type-button-m-size);
  letter-spacing: var(--type-button-m-tracking);
  line-height: var(--type-button-m-line);
  font-weight: var(--type-button-m-weight);
}

.app-button--l {
  --app-button-height: var(--control-h-l);
  min-height: var(--app-button-height);
  padding: var(--pad-button-l-vertical) var(--pad-button-l-horizontal);
  font-size: var(--type-button-l-size);
  letter-spacing: var(--type-button-l-tracking);
  line-height: var(--type-button-l-line);
  font-weight: var(--type-button-l-weight);
}
@media (max-width: 767px) {
  .app-button--m {
    --app-button-height: var(--control-h-m);
    padding: var(--pad-button-s-vertical) var(--pad-button-s-horizontal);
  }
}
@media (max-width: 767px) and (pointer: coarse) {
  .app-button--m {
    --app-button-height: var(--button-height-m);
  }
}
@media (pointer: coarse) {
  .app-button--xs,
  .app-button--s {
    --app-button-height: var(--button-height-m);
    padding: var(--pad-button-s-vertical) var(--pad-button-s-horizontal);
  }
}

.app-button--block {
  width: 100%;
}

.app-button--icon {
  flex-shrink: 0;
  width: var(--app-button-height);
  padding: 0;
}

.app-button:disabled,
.app-button[aria-disabled='true'] {
  cursor: not-allowed;
  opacity: 0.55;
}

.app-button--primary {
  background: var(--accent);
  color: var(--on-accent);
  transition: var(--theme-transition);
}

.app-button--primary:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--accent-hover);
  transition: var(--theme-transition);
}

.app-button--primary:active:not(:disabled):not([aria-disabled='true']) {
  background: var(--accent-pressed);
  transition: var(--theme-transition);
}

.app-button--secondary {
  background: var(--surface);
  color: var(--text-1);
  border-color: var(--border-strong);
  transition: var(--theme-transition);
}

.app-button--secondary:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--surface-hover);
  transition: var(--theme-transition);
}

.app-button--secondary:active:not(:disabled):not([aria-disabled='true']) {
  background: var(--surface-2);
  transition: var(--theme-transition);
}

.app-button--soft {
  background: var(--accent-soft-2);
  color: var(--accent-text);
  transition: var(--theme-transition);
}

.app-button--soft:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--accent-soft);
  transition: var(--theme-transition);
}

.app-button--ghost {
  background: transparent;
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-button--ghost:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--surface-hover);
  color: var(--text-1);
  transition: var(--theme-transition);
}

.app-button--danger {
  background: var(--danger-solid);
  color: var(--on-danger);
  transition: var(--theme-transition);
}

.app-button--danger:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--danger-solid-hover);
  transition: var(--theme-transition);
}

.app-button--soft[aria-pressed='true'],
.app-button--soft[aria-current='page'],
.app-button--secondary[aria-pressed='true'],
.app-button--secondary[aria-current='page'],
.app-button--ghost[aria-pressed='true'],
.app-button--ghost[aria-current='page'] {
  background: var(--accent-soft);
  color: var(--accent-text);
  transition: var(--theme-transition);
}

.app-button:focus-visible {
  outline: 1.5px solid var(--focus-border);
  outline-offset: 2px;
}
</style>
