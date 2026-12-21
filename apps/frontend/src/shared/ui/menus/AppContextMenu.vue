<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, useId, watch } from 'vue';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import AppContextMenuTrigger from './AppContextMenuTrigger.vue';
import AppMenu from './AppMenu.vue';
import {
  CONTEXT_MENU_LONG_PRESS_MS,
  CONTEXT_MENU_MODAL_QUERY,
  CONTEXT_MENU_PRESS_SLOP,
  SEARCH_CONTEXT_TARGET,
  type ContextMenuItem,
  type ContextMenuTriggerAttrs,
  type MenuContext,
  type MenuItem,
} from './types';
import { matchesShortcut, shortcutAria } from '@/shared/navigation/shortcuts';

type ContextEvent = MouseEvent | KeyboardEvent | PointerEvent;

const props = withDefaults(
  defineProps<{
    items?: readonly ContextMenuItem[];
    quickActions?: readonly ContextMenuItem[];
    quickActionsFor?: (target: HTMLElement) => readonly ContextMenuItem[];
    itemsFor?: (target: HTMLElement) => readonly ContextMenuItem[] | undefined;
    sourceFor?: (target: HTMLElement) => HTMLElement | null;
    label: string;
    as?: 'div' | 'li' | 'article' | 'section';
    showTrigger?: boolean;
    triggerSize?: 's' | 'm' | 'l';
    contextual?: boolean;
    documentWide?: boolean;
    searchable?: boolean;
    disabled?: boolean;
    beforeOpen?: (context: { target: HTMLElement; event: ContextEvent }) => Promise<void> | void;
  }>(),
  {
    items: () => [],
    quickActions: () => [],
    quickActionsFor: undefined,
    itemsFor: undefined,
    sourceFor: undefined,
    searchable: false,
    as: undefined,
    showTrigger: false,
    triggerSize: 's',
    contextual: true,
    documentWide: false,
    disabled: false,
    beforeOpen: undefined,
  },
);

const emit = defineEmits<{ select: [item: MenuItem, target: HTMLElement | null] }>();
const menuId = `context-${useId()}`;
const area = ref<HTMLElement | null>(null);
const menuContext = shallowRef<MenuContext>();
const activeTarget = computed(() => menuContext.value?.target ?? null);
const menuItems = computed(() => commandsAt(activeTarget.value));
const menuQuickActions = computed(() =>
  activeTarget.value && props.quickActionsFor
    ? props.quickActionsFor(activeTarget.value)
    : props.quickActions,
);
const hasCommands = computed(() => hasAction(menuItems.value));
const open = defineModel<boolean>({ default: false });
const point = ref<{ x: number; y: number } | null>(null);
const anchor = ref<HTMLElement | null>(null);
const mobile = useMediaQuery(CONTEXT_MENU_MODAL_QUERY);
const popupRole = computed(() => (mobile.value ? 'dialog' : 'menu'));
const popupId = computed(() => (mobile.value ? `${menuId}-dialog` : menuId));
const source = computed(() => {
  const target = activeTarget.value;
  return target ? (props.sourceFor?.(target) ?? null) : null;
});
const initialFocus = ref<'first' | 'last'>('first');
let pressTimer: ReturnType<typeof setTimeout> | undefined;
let pressStart: { id: number; x: number; y: number; target: HTMLElement } | null = null;
let completedPress: HTMLElement | null = null;
let suppressContextUntil = 0;
let suppressClickUntil = 0;
let releaseGuard: AbortController | null = null;
let releaseTimer: ReturnType<typeof setTimeout> | undefined;
let generation = 0;

const NATIVE_CONTEXT = [
  `input:not([type="button"], [type="submit"], [type="reset"], [type="checkbox"], [type="radio"], [type="range"], [type="color"], [type="file"], ${SEARCH_CONTEXT_TARGET})`,
  'textarea',
  '[contenteditable]:not([contenteditable="false"])',
  '[data-native-context]',
  '[data-no-context-menu]',
].join(', ');
const TOUCH_EXCLUDED =
  'a, button, select, input, [role="menu"], [role="dialog"], dialog, .app-dialog';

function menuTarget(event: Event): HTMLElement | null {
  const target = event.target;
  if (target instanceof HTMLElement) return target;
  return target instanceof Element ? target.parentElement : null;
}

function commandsAt(target: HTMLElement | null): readonly ContextMenuItem[] {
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

function eligible(target: HTMLElement, touch = false): boolean {
  if (!area.value || target.closest(NATIVE_CONTEXT) || target.closest('[inert]')) return false;
  if (!touch) return true;
  const excluded = target.closest(TOUCH_EXCLUDED);
  return (
    !!scopedTrigger(target) ||
    !excluded ||
    !area.value.contains(excluded) ||
    excluded.hasAttribute('data-context-long-press')
  );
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
  menuContext.value = { target, generation: request };
  anchor.value =
    scopedTrigger(target) ??
    triggerElement() ??
    target.closest<HTMLElement>('button, a[href], input, select, [tabindex]') ??
    target;
  point.value = position;
  initialFocus.value = focus;
  open.value = true;
}

async function show(event: ContextEvent): Promise<void> {
  if (!props.contextual || props.disabled) return;
  if (event.defaultPrevented || (event.shiftKey && event.type === 'contextmenu')) return;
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
  const touchMenu =
    event.type === 'contextmenu' && 'pointerType' in event && event.pointerType === 'touch';
  if (!target || !eligible(target, touchMenu) || !hasAction(commandsAt(target))) return;
  event.preventDefault();
  event.stopPropagation();
  if (event.type === 'contextmenu' && pressStart?.target.contains(target)) {
    completedPress = pressStart.target;
    suppressClickUntil = Date.now() + 800;
    guardTouchRelease(pressStart.id);
    cancelPress();
  }
  if (open.value && (mobile.value || activeTarget.value === target)) return;
  if (document.getElementById(`${menuId}-layer`)?.contains(target)) return;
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

function clearTouchRelease(): void {
  releaseGuard?.abort();
  releaseGuard = null;
  clearTimeout(releaseTimer);
  releaseTimer = undefined;
}

function guardTouchRelease(pointerId: number): void {
  clearTouchRelease();
  releaseGuard = new AbortController();
  const options = { capture: true, signal: releaseGuard.signal };
  const finish = (event: PointerEvent) => {
    if (event.pointerId !== pointerId) return;
    clearTimeout(releaseTimer);
    releaseTimer = setTimeout(clearTouchRelease, 800);
  };
  // Opening a modal during a held touch can retarget its trailing click to
  // the modal or its backdrop. Consume that gesture before overlay handlers.
  window.addEventListener(
    'click',
    (event) => {
      if (
        !(event instanceof PointerEvent) ||
        event.pointerType !== 'touch' ||
        event.pointerId !== pointerId
      )
        return;
      event.preventDefault();
      event.stopImmediatePropagation();
      suppressClickUntil = 0;
      clearTouchRelease();
    },
    options,
  );
  window.addEventListener('pointerdown', clearTouchRelease, options);
  window.addEventListener('pointerup', finish, options);
  window.addEventListener('pointercancel', finish, options);
  window.addEventListener('blur', clearTouchRelease, { signal: releaseGuard.signal });
}

function pointerDown(event: PointerEvent): void {
  if (!props.contextual || props.disabled || event.defaultPrevented) return;
  if (event.pointerType !== 'touch' || event.button !== 0) return;
  if (pressStart && pressStart.id !== event.pointerId) {
    cancelPress();
    return;
  }
  const target = menuTarget(event);
  if (!target || !eligible(target, true) || scopedTrigger(target) || !hasAction(commandsAt(target)))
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
    guardTouchRelease(start.id);
    if (!open.value) void openAt(start.target, { x: start.x, y: start.y }, event);
  }, CONTEXT_MENU_LONG_PRESS_MS);
}

function pointerMove(event: PointerEvent): void {
  if (!pressStart || event.pointerId !== pressStart.id) return;
  if (
    Math.abs(event.clientX - pressStart.x) > CONTEXT_MENU_PRESS_SLOP ||
    Math.abs(event.clientY - pressStart.y) > CONTEXT_MENU_PRESS_SLOP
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

function triggerAttrs(key?: string | number): ContextMenuTriggerAttrs {
  const contextKey = key === undefined ? undefined : String(key);
  const active = Boolean(
    open.value && anchor.value && anchor.value.dataset.contextKey === contextKey,
  );
  return {
    'data-context-trigger': menuId,
    'data-context-key': contextKey,
    'aria-haspopup': popupRole.value,
    'aria-expanded': active,
    'aria-controls': active ? popupId.value : undefined,
    'aria-keyshortcuts': shortcutAria('contextMenu'),
    onClick: toggleTrigger,
  };
}

function keydown(event: KeyboardEvent): void {
  if (event.defaultPrevented || props.disabled) return;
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

function select(item: MenuItem, context?: MenuContext): void {
  if (!context?.target.isConnected) return;
  if (props.beforeOpen && context.generation !== generation) return;
  emit('select', item, context.target);
}

watch([hasCommands, () => props.disabled], ([available, disabled]) => {
  if (!available || disabled) {
    generation++;
    open.value = false;
    cancelPress();
  }
});
function showOutsideArea(event: MouseEvent | KeyboardEvent): void {
  if (!props.documentWide) return;
  const target = menuTarget(event);
  if (!target || area.value?.contains(target)) return;
  if (event instanceof KeyboardEvent) keydown(event);
  else void show(event);
}
onMounted(() => {
  if (!props.documentWide) return;
  document.addEventListener('contextmenu', showOutsideArea);
  document.addEventListener('keydown', showOutsideArea);
});
onBeforeUnmount(() => {
  document.removeEventListener('contextmenu', showOutsideArea);
  document.removeEventListener('keydown', showOutsideArea);
  generation++;
  cancelPress();
  clearTouchRelease();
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
    <AppContextMenuTrigger
      v-if="showTrigger && hasCommands"
      v-bind="triggerAttrs()"
      :label="label"
      :size="triggerSize"
      :disabled="disabled"
    />
    <AppMenu
      v-if="props.contextual || props.showTrigger || props.itemsFor"
      v-model="open"
      :id="menuId"
      :items="menuItems"
      :quick-actions="menuQuickActions"
      :label="label"
      :anchor="anchor"
      :point="point"
      :searchable="searchable"
      :initial-focus="initialFocus"
      :source="source"
      context-menu
      :menu-context="menuContext"
      :close-on-anchor="!showTrigger && !itemsFor"
      @select="select"
    />
  </component>
</template>

<style scoped>
.app-context-menu {
  display: contents;
}
</style>
