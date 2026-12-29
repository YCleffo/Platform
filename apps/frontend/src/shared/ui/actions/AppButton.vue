<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink, type RouteLocationRaw } from 'vue-router';
import { AppIcon, LoaderCircle } from '@/shared/ui/icons';
import { vTooltip } from '@/shared/ui/overlays/tooltip';

interface Props {
  variant?: 'primary' | 'secondary' | 'soft' | 'ghost' | 'text' | 'danger';
  size?: 'xs' | 's' | 'm' | 'l';
  /** Compact targets are for closely spaced actions in lists and panels. */
  touchTarget?: 'default' | 'compact';
  type?: 'button' | 'submit' | 'reset';
  loading?: boolean;
  /** Render a supplied icon in the default slot, with the same geometry as a named icon. */
  iconOnly?: boolean;
  disabled?: boolean;
  block?: boolean;
  /** Fill remaining space in a wrapping action row without pushing siblings out. */
  grow?: boolean;
  /** Match the clipping corners when this action sits flush against a scrollport edge. */
  scrollEdge?: 'start' | 'end';
  align?: 'start' | 'center';
  icon?: string;
  /** Use the icon's accessible name as visible text in expanded actions. */
  showLabel?: boolean;
  leadingIcon?: string;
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
  touchTarget: 'default',
  type: 'button',
  loading: false,
  iconOnly: false,
  disabled: false,
  block: false,
  grow: false,
  align: 'center',
  to: undefined,
  href: undefined,
  target: undefined,
  rel: undefined,
  tooltip: undefined,
});

const isDisabled = computed(() => props.disabled || props.loading);
const compactIcon = computed(() => Boolean(props.icon && !props.showLabel) || props.iconOnly);
const buttonIcon = computed(() => props.icon ?? props.leadingIcon);
const isLink = computed(() => props.to !== undefined || props.href !== undefined);
const iconSize = computed(
  () =>
    ({ xs: 'var(--icon-s)', s: 'var(--icon-control)', m: 'var(--icon-m)', l: 'var(--icon-brand)' })[
      props.size
    ],
);
const rootTag = computed(() => {
  if (!isLink.value) return 'button';
  return !isDisabled.value && props.to !== undefined ? RouterLink : 'a';
});
const rootAttrs = computed(() => {
  if (isLink.value && isDisabled.value) {
    return {
      role: 'link',
      onClickCapture: blockDisabledLink,
      onAuxclickCapture: blockDisabledLink,
    };
  }
  if (props.to !== undefined) return { to: props.to, target: props.target, rel: props.rel };
  if (props.href !== undefined) {
    return { href: props.href, target: props.target, rel: props.rel };
  }
  return {};
});

// Enabled buttons must receive even a click in the same tick as their creation.
// Only disabled links need to intercept events before the caller's handler.
function blockDisabledLink(event: MouseEvent): void {
  event.preventDefault();
  event.stopImmediatePropagation();
}
</script>

<template>
  <component
    :is="rootTag"
    v-tooltip="tooltip ?? compactIcon"
    v-bind="rootAttrs"
    :type="isLink ? undefined : type"
    class="app-button"
    :class="[
      `app-button--${variant}`,
      `app-button--${size}`,
      scrollEdge && `app-button--scroll-${scrollEdge}`,
      {
        'app-button--block': block,
        'app-button--grow': grow,
        'app-button--start': align === 'start',
        'app-button--icon': compactIcon,
        'app-button--compact-touch': touchTarget === 'compact',
      },
    ]"
    :disabled="isLink ? undefined : isDisabled"
    :aria-disabled="isLink && isDisabled ? 'true' : undefined"
    :tabindex="isLink && isDisabled ? -1 : undefined"
    :aria-label="label"
    :aria-busy="loading ? 'true' : undefined"
  >
    <span class="app-button__content">
      <AppIcon
        v-if="buttonIcon"
        :class="{ 'app-button__leading': !icon || showLabel }"
        :name="buttonIcon"
        :size="iconSize"
      />
      <slot v-if="!icon || showLabel">{{ showLabel ? label : '' }}</slot>
    </span>
    <span
      v-if="loading"
      class="app-button__loader"
      aria-hidden="true"
    >
      <LoaderCircle size="var(--icon-control)" />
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
  border: var(--control-stroke) solid transparent;
  border-radius: var(--radius-control-m);
  cursor: pointer;
  user-select: none;
  white-space: normal;
  overflow-wrap: break-word;
  text-align: center;
  text-decoration: none;
  /* Theme changes crossfade at the document level. Button states respond immediately. */
  transition: none;
}

.app-button__content {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: inherit;
  min-width: 0;
  max-width: 100%;
}

.app-button--start {
  justify-content: flex-start;
  text-align: start;
}

.app-button--start .app-button__content {
  justify-content: flex-start;
  flex: 1;
}

.app-button[aria-busy='true'] .app-button__content {
  opacity: 0;
}

.app-button__leading {
  flex: none;
}

.app-button__loader {
  position: absolute;
  inset: 0;
  display: grid;
  place-items: center;
  pointer-events: none;
}

.app-button--xs {
  --app-button-height: var(--control-size-xs);
  min-height: var(--app-button-height);
  padding: var(--space-4) var(--space-8);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.app-button--s {
  --app-button-height: var(--control-size-s);
  min-height: var(--app-button-height);
  padding: var(--pad-button-s-vertical) var(--pad-button-s-horizontal);
  font-size: var(--type-button-s-size);
  letter-spacing: var(--type-button-s-tracking);
  line-height: var(--type-button-s-line);
  font-weight: var(--type-button-s-weight);
}

.app-button--m {
  --app-button-height: var(--control-size-m);
  min-height: var(--app-button-height);
  padding: var(--pad-button-m-vertical) var(--pad-button-m-horizontal);
  font-size: var(--type-button-m-size);
  letter-spacing: var(--type-button-m-tracking);
  line-height: var(--type-button-m-line);
  font-weight: var(--type-button-m-weight);
}

.app-button--l {
  --app-button-height: var(--control-size-l);
  min-height: var(--app-button-height);
  padding: var(--pad-button-l-vertical) var(--pad-button-l-horizontal);
  font-size: var(--type-button-l-size);
  letter-spacing: var(--type-button-l-tracking);
  line-height: var(--type-button-l-line);
  font-weight: var(--type-button-l-weight);
}
@media (pointer: coarse), (max-width: 767px) {
  .app-button {
    --app-button-touch-min: var(--action-touch-min);
    min-height: max(var(--app-button-height), var(--app-button-touch-min));
  }

  .app-button--compact-touch {
    --app-button-touch-min: var(--control-h-s);
  }

  .app-button--compact-touch.app-button--s {
    --app-button-height: var(--control-h-s);
  }

  .app-button--icon {
    min-width: var(--app-button-touch-min);
  }
}

.app-button--block {
  width: 100%;
}

.app-button--grow {
  flex-grow: 1;
}

.app-button--block[type='submit'] {
  min-height: max(var(--app-button-height), var(--action-touch-min));
}

.app-button--scroll-start {
  border-start-start-radius: var(--radius-scroll-clip);
  border-start-end-radius: var(--radius-scroll-clip);
}

.app-button--scroll-end {
  border-end-start-radius: var(--radius-scroll-clip);
  border-end-end-radius: var(--radius-scroll-clip);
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
}

.app-button--primary:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--accent-hover);
}

.app-button--primary:active:not(:disabled):not([aria-disabled='true']) {
  background: var(--accent-pressed);
}

.app-button--secondary {
  background: var(--surface);
  color: var(--text-1);
  border-color: var(--border-strong);
}

.app-button--secondary:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--surface-hover);
}

.app-button--secondary:active:not(:disabled):not([aria-disabled='true']) {
  background: var(--surface-2);
}

.app-button--soft {
  background: var(--accent-soft-2);
  color: var(--accent-text);
}

.app-button--soft:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--accent-soft);
}

.app-button--soft:active:not(:disabled, [aria-disabled='true']) {
  background: var(--accent-soft-2);
}

.app-button--ghost {
  background: transparent;
  color: var(--text-2);
}

.app-button--ghost:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--surface-hover);
  color: var(--text-1);
}

.app-button--ghost:active:not(:disabled, [aria-disabled='true']) {
  background: var(--surface-2);
  color: var(--text-1);
}

.app-button--text {
  background: transparent;
  color: var(--text-2);
}

.app-button--text:hover:not(:disabled, [aria-disabled='true']),
.app-button--text:active:not(:disabled, [aria-disabled='true']) {
  color: var(--text-1);
}

.app-button--danger {
  background: var(--danger-solid);
  color: var(--on-danger);
}

.app-button--danger:hover:not(:disabled):not([aria-disabled='true']) {
  background: var(--danger-solid-hover);
}

.app-button--danger:active:not(:disabled, [aria-disabled='true']) {
  background: var(--danger-solid);
}

.app-button--soft[aria-pressed='true'],
.app-button--soft[aria-current='page'],
.app-button--secondary[aria-pressed='true'],
.app-button--secondary[aria-current='page'],
.app-button--ghost[aria-pressed='true'],
.app-button--ghost[aria-current='page'] {
  background: var(--accent-soft);
  color: var(--accent-text);
}

.app-button:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.app-button--primary:focus-visible,
.app-button--danger:focus-visible {
  outline-color: currentColor;
}
</style>
