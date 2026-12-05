<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue';
import AppMenu from './AppMenu.vue';
import type { MenuItem } from './types';

type ContextEvent = MouseEvent | KeyboardEvent | PointerEvent;

const LONG_PRESS_MS = 500;
const MOVE_SLOP = 10;

const props = withDefaults(
  defineProps<{
    items: readonly MenuItem[];
    label: string;
    searchable?: boolean;
    disabled?: boolean;
    beforeOpen?: (context: { target: HTMLElement; event: ContextEvent }) => Promise<void> | void;
  }>(),
  {
    searchable: false,
    disabled: false,
    beforeOpen: undefined,
  },
);

const emit = defineEmits<{ select: [item: MenuItem] }>();
const open = ref(false);
const point = ref<{ x: number; y: number } | null>(null);
const anchor = ref<HTMLElement | null>(null);
let pressTimer: ReturnType<typeof setTimeout> | undefined;
let pressStart: { x: number; y: number; target: HTMLElement } | null = null;
let suppressContextUntil = 0;
let suppressClickUntil = 0;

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

function eligible(target: HTMLElement): boolean {
  return target.closest(EXCLUDED) === null;
}

async function openAt(
  target: HTMLElement,
  position: { x: number; y: number },
  event: ContextEvent,
) {
  anchor.value = target.closest<HTMLElement>('[tabindex]') ?? target;
  point.value = position;
  if (props.beforeOpen) {
    await props.beforeOpen({ target, event });
  }
  open.value = true;
}

async function show(event: ContextEvent): Promise<void> {
  if (props.disabled) return;
  if (event.defaultPrevented || (event.shiftKey && event instanceof MouseEvent)) return;
  if (event.type === 'contextmenu' && Date.now() < suppressContextUntil) {
    suppressContextUntil = 0;
    event.preventDefault();
    event.stopPropagation();
    return;
  }
  const target = event.target instanceof HTMLElement ? event.target : null;
  if (!target || !eligible(target)) return;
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
  if (props.disabled || event.pointerType !== 'touch' || event.button !== 0) return;
  const target = event.target instanceof HTMLElement ? event.target : null;
  if (!target || !eligible(target)) return;
  cancelPress();
  pressStart = { x: event.clientX, y: event.clientY, target };
  pressTimer = setTimeout(() => {
    pressTimer = undefined;
    const start = pressStart;
    pressStart = null;
    if (!start || props.disabled) return;
    suppressContextUntil = Date.now() + 1_000;
    suppressClickUntil = Date.now() + 800;
    void openAt(start.target, { x: start.x, y: start.y }, event);
  }, LONG_PRESS_MS);
}

function pointerMove(event: PointerEvent): void {
  if (!pressStart) return;
  if (
    Math.abs(event.clientX - pressStart.x) > MOVE_SLOP ||
    Math.abs(event.clientY - pressStart.y) > MOVE_SLOP
  ) {
    cancelPress();
  }
}

function suppressClick(event: MouseEvent): void {
  if (Date.now() >= suppressClickUntil) return;
  suppressClickUntil = 0;
  event.preventDefault();
  event.stopPropagation();
}

function keydown(event: KeyboardEvent): void {
  if (event.key === 'ContextMenu' || (event.key === 'F10' && event.shiftKey)) {
    void show(event);
  }
}

onBeforeUnmount(cancelPress);
</script>

<template>
  <div
    class="app-context-menu"
    @contextmenu="show"
    @pointerdown="pointerDown"
    @pointermove="pointerMove"
    @pointerup="cancelPress"
    @pointercancel="cancelPress"
    @pointerleave="cancelPress"
    @click.capture="suppressClick"
    @keydown="keydown"
  >
    <slot />
    <AppMenu
      v-model="open"
      :items="items"
      :label="label"
      :anchor="anchor"
      :point="point"
      :searchable="searchable"
      close-on-anchor
      @select="emit('select', $event)"
    />
  </div>
</template>

<style scoped>
.app-context-menu {
  display: contents;
}
</style>
