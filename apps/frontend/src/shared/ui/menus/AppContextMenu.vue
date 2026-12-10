<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import { MoreHorizontal } from '@/shared/ui/icons';
import AppIconButton from '../actions/AppIconButton.vue';
import AppMenu from './AppMenu.vue';
import type { MenuItem } from './types';
import { matchesShortcut, shortcutAria } from '@/shared/navigation/shortcuts';

type ContextEvent = MouseEvent | KeyboardEvent | PointerEvent;

const LONG_PRESS_MS = 500;
const MOVE_SLOP = 10;

const props = withDefaults(
  defineProps<{
    items?: readonly MenuItem[];
    quickActions?: readonly MenuItem[];
    itemsFor?: (target: HTMLElement) => readonly MenuItem[] | undefined;
    label: string;
    as?: 'div' | 'li' | 'article' | 'section';
    showTrigger?: boolean;
    triggerSize?: 's' | 'm' | 'l';
    contextual?: boolean;
    searchable?: boolean;
    disabled?: boolean;
    beforeOpen?: (context: { target: HTMLElement; event: ContextEvent }) => Promise<void> | void;
  }>(),
  {
    items: () => [],
    quickActions: () => [],
    itemsFor: undefined,
    searchable: false,
    as: undefined,
    showTrigger: false,
    triggerSize: 's',
    contextual: true,
    disabled: false,
    beforeOpen: undefined,
  },
);

const emit = defineEmits<{ select: [item: MenuItem, target: HTMLElement | null] }>();
const menuId = `context-${useId()}`;
const area = ref<HTMLElement | null>(null);
const activeTarget = ref<HTMLElement | null>(null);
const menuItems = computed(() => commandsAt(activeTarget.value));
const hasCommands = computed(() => hasAction(menuItems.value));
const open = ref(false);
const point = ref<{ x: number; y: number } | null>(null);
const anchor = ref<HTMLElement | null>(null);
const initialFocus = ref<'first' | 'last'>('first');
let pressTimer: ReturnType<typeof setTimeout> | undefined;
let pressStart: { id: number; x: number; y: number; target: HTMLElement } | null = null;
let completedPress: HTMLElement | null = null;
let suppressContextUntil = 0;
let suppressClickUntil = 0;
let generation = 0;

const EXCLUDED = [
  'input',
  'textarea',
  'select',
  '[contenteditable]:not([contenteditable="false"])',
  'a',
  'button',
  '[role="menu"]',
  '[role="dialog"]',
  'dialog',
  '.app-dialog',
  '[data-native-context]',
  '[data-no-context-menu]',
].join(', ');

function menuTarget(event: Event): HTMLElement | null {
  const target = event.target;
  if (target instanceof HTMLElement) return target;
  return target instanceof Element ? target.parentElement : null;
}

function commandsAt(target: HTMLElement | null): readonly MenuItem[] {
  if (props.itemsFor) return (target ? props.itemsFor(target) : undefined) ?? [];
  return props.items;
}

function hasAction(items: readonly MenuItem[]): boolean {
  return items.some((item) => !item.kind || item.kind === 'item');
}

function scopedTrigger(target: HTMLElement | null): HTMLElement | null {
  const button = target?.closest<HTMLElement>(`[data-context-trigger="${menuId}"]`) ?? null;
  return button && area.value?.contains(button) ? button : null;
}

function eligible(target: HTMLElement): boolean {
  const excluded = target.closest(EXCLUDED);
  // Dialogs nested in a broad wrapper keep their native menu. A local menu
  // inside a dialog is scoped to its own surface and may open normally.
  return !!area.value && (!!scopedTrigger(target) || !excluded || !area.value.contains(excluded));
}

function isCompletedPress(target: HTMLElement | null): boolean {
  return target !== null && completedPress !== null && completedPress.contains(target);
}

function triggerElement(): HTMLElement | null {
  return props.showTrigger
    ? (area.value?.querySelector<HTMLElement>(`[data-context-trigger="${menuId}"]`) ?? null)
    : null;
}

async function openAt(
  target: HTMLElement,
  position: { x: number; y: number } | null,
  event: ContextEvent,
  focus: 'first' | 'last' = 'first',
) {
  const request = ++generation;
  if (props.beforeOpen) await props.beforeOpen({ target, event });
  if (
    request !== generation ||
    props.disabled ||
    !hasAction(commandsAt(target)) ||
    !target.isConnected
  )
    return;
  activeTarget.value = target;
  anchor.value =
    scopedTrigger(target) ??
    triggerElement() ??
    target.closest<HTMLElement>('[tabindex]') ??
    target;
  point.value = position;
  initialFocus.value = focus;
  open.value = true;
}

async function show(event: ContextEvent): Promise<void> {
  if (!props.contextual || props.disabled) return;
  if (event.defaultPrevented || (event.shiftKey && event instanceof MouseEvent)) return;
  const target = menuTarget(event);
  if (
    event.type === 'contextmenu' &&
    isCompletedPress(target) &&
    Date.now() < suppressContextUntil
  ) {
    suppressContextUntil = 0;
    event.preventDefault();
    event.stopPropagation();
    return;
  }
  if (!target || !eligible(target) || !hasAction(commandsAt(target))) return;
  event.preventDefault();
  event.stopPropagation();
  const rect = target.getBoundingClientRect();
  await openAt(
    target,
    event instanceof MouseEvent
      ? { x: event.clientX, y: event.clientY }
      : { x: rect.left + 8, y: rect.top + 8 },
    event,
  );
}

function cancelPress(): void {
  if (pressTimer !== undefined) {
    clearTimeout(pressTimer);
    pressTimer = undefined;
  }
  pressStart = null;
}

function pointerDown(event: PointerEvent): void {
  if (!props.contextual || props.disabled || event.defaultPrevented) return;
  if (event.pointerType !== 'touch' || event.button !== 0) return;
  if (pressStart && pressStart.id !== event.pointerId) {
    cancelPress();
    return;
  }
  const target = menuTarget(event);
  if (!target || !eligible(target) || scopedTrigger(target) || !hasAction(commandsAt(target)))
    return;
  // The nearest eligible context owns the gesture. Do not preventDefault or
  // capture the pointer: native scrolling must still cancel the long press.
  event.stopPropagation();
  cancelPress();
  completedPress = null;
  pressStart = { id: event.pointerId, x: event.clientX, y: event.clientY, target };
  pressTimer = setTimeout(() => {
    pressTimer = undefined;
    const start = pressStart;
    pressStart = null;
    if (!start || props.disabled || !start.target.isConnected) return;
    completedPress = start.target;
    suppressContextUntil = Date.now() + 1_000;
    suppressClickUntil = Date.now() + 800;
    void openAt(start.target, { x: start.x, y: start.y }, event);
  }, LONG_PRESS_MS);
}

function pointerMove(event: PointerEvent): void {
  if (!pressStart || event.pointerId !== pressStart.id) return;
  if (
    Math.abs(event.clientX - pressStart.x) > MOVE_SLOP ||
    Math.abs(event.clientY - pressStart.y) > MOVE_SLOP
  ) {
    cancelPress();
  }
}

function suppressClick(event: MouseEvent): void {
  if (!isCompletedPress(menuTarget(event)) || Date.now() >= suppressClickUntil) return;
  suppressClickUntil = 0;
  event.preventDefault();
  event.stopPropagation();
}

function toggleTrigger(event: MouseEvent): void {
  const trigger = scopedTrigger(menuTarget(event)) ?? triggerElement();
  if (!trigger) return;
  event.stopPropagation();
  if (open.value && anchor.value === trigger) {
    generation++;
    open.value = false;
    return;
  }
  void openAt(trigger, null, event);
}

function triggerAttrs(key: string | number) {
  const active = open.value && anchor.value?.dataset.contextKey === String(key);
  return {
    'data-context-trigger': menuId,
    'data-context-key': String(key),
    'aria-haspopup': 'menu' as const,
    'aria-expanded': active,
    'aria-controls': active ? menuId : undefined,
    'aria-keyshortcuts': shortcutAria('contextMenu'),
    onClick: toggleTrigger,
  };
}

function keydown(event: KeyboardEvent): void {
  const target = menuTarget(event);
  const trigger = scopedTrigger(target) ?? triggerElement();
  const contextKey = event.key === 'ContextMenu' || matchesShortcut(event, 'contextMenu');
  if (
    target &&
    trigger?.contains(target) &&
    (contextKey || ['ArrowDown', 'ArrowUp'].includes(event.key))
  ) {
    event.preventDefault();
    event.stopPropagation();
    void openAt(trigger, null, event, event.key === 'ArrowUp' ? 'last' : 'first');
  } else if (contextKey) {
    void show(event);
  }
}

watch([hasCommands, () => props.disabled], ([available, disabled]) => {
  if (!available || disabled) {
    generation++;
    open.value = false;
    cancelPress();
  }
});
onBeforeUnmount(() => {
  generation++;
  cancelPress();
});
</script>

<template>
  <component
    :is="props.as ?? 'div'"
    ref="area"
    :class="{ 'app-context-menu': props.as === undefined }"
    @contextmenu="show"
    @pointerdown="pointerDown"
    @pointermove="pointerMove"
    @pointerup="cancelPress"
    @pointercancel="cancelPress"
    @pointerleave="cancelPress"
    @click.capture="suppressClick"
    @keydown="keydown"
  >
    <slot :trigger-attrs="triggerAttrs" />
    <AppIconButton
      v-if="showTrigger && hasCommands"
      :label="label"
      :size="triggerSize"
      :disabled="disabled"
      :data-context-trigger="menuId"
      aria-haspopup="menu"
      :aria-keyshortcuts="shortcutAria('contextMenu')"
      :aria-expanded="open"
      :aria-controls="open ? menuId : undefined"
      @click="toggleTrigger"
    >
      <MoreHorizontal
        :size="18"
        aria-hidden="true"
      />
    </AppIconButton>
    <AppMenu
      v-if="props.contextual || props.showTrigger || props.itemsFor"
      v-model="open"
      :id="menuId"
      :items="menuItems"
      :quick-actions="quickActions"
      :label="label"
      :anchor="anchor"
      :point="point"
      :searchable="searchable"
      :initial-focus="initialFocus"
      context-menu
      :close-on-anchor="!showTrigger && !itemsFor"
      @select="emit('select', $event, activeTarget)"
    />
  </component>
</template>

<style scoped>
.app-context-menu {
  display: contents;
}
</style>
