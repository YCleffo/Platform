<script setup lang="ts">
import { dismissTooltip, vTooltip } from '@/shared/ui/overlays/tooltip';
import { nextTick, onBeforeUnmount, ref, useId } from 'vue';
import { useI18n } from 'vue-i18n';
import { matchesShortcut, shortcutAria, shortcutLabel } from '@/shared/navigation/shortcuts';

defineOptions({ inheritAttrs: false });
const props = defineProps<{ itemLabel?: (item: string) => string; plain?: boolean }>();
const items = defineModel<string[]>({ default: () => [] });
const { t } = useI18n();
const instructions = useId();
const announcement = ref('');
const list = ref<HTMLUListElement | null>(null);
const handles = ref<HTMLButtonElement[]>([]);
const dragIndex = ref<number | null>(null);
const overIndex = ref<number | null>(null);
const dragStep = ref(0);
const ghost = ref<{ x: number; y: number; width: number; height: number }>();
let pointerId: number | null = null;
let dragRects: Array<{ top: number; height: number }> = [];
let pointerY = 0;
let pointerInset = 0;
let initialListTop = 0;
let scrollFrame = 0;
let previousUserSelect = '';
let previousCursor = '';
let scrollParents: HTMLElement[] = [];
let lastFrame = 0;
let activeHandle: HTMLButtonElement | null = null;
let dragEvents: AbortController | undefined;

function focusItem(index: number, preventScroll = false): void {
  void nextTick(() => handles.value[index]?.focus({ preventScroll }));
}
defineExpose({ focusItem });

function move(index: number, target: number, preventScroll = false): void {
  if (target < 0 || target >= items.value.length || target === index) return;
  const next = [...items.value];
  const [moved] = next.splice(index, 1);
  if (moved === undefined) return;
  next.splice(target, 0, moved);
  items.value = next;
  announcement.value = t('sortable.moved', {
    label: props.itemLabel?.(moved) ?? moved,
    position: target + 1,
    count: next.length,
  });
  focusItem(target, preventScroll);
  void nextTick(dismissTooltip);
}

function elements(): HTMLElement[] {
  return Array.from(list.value?.children ?? []) as HTMLElement[];
}

function targetIndex(pointerY: number): number {
  let target = dragRects.length;
  for (let index = 0; index < dragRects.length; index += 1) {
    const rect = dragRects[index];
    if (rect !== undefined && pointerY < rect.top + rect.height / 2) {
      target = index;
      break;
    }
  }
  if (dragIndex.value !== null && target > dragIndex.value) target -= 1;
  return Math.max(0, Math.min(dragRects.length - 1, target));
}

function scrollContainers(node: HTMLElement | null): HTMLElement[] {
  const containers: HTMLElement[] = [];
  for (let el = node; el && el !== document.body; el = el.parentElement) {
    if (/(auto|scroll|overlay)/.test(getComputedStyle(el).overflowY)) containers.push(el);
  }
  const page = document.scrollingElement;
  if (page instanceof HTMLElement) containers.push(page);
  return containers;
}

function updatePosition(): void {
  if (!list.value) return;
  const shift = list.value.getBoundingClientRect().top - list.value.scrollTop - initialListTop;
  if (ghost.value) ghost.value.y = pointerY - pointerInset;
  overIndex.value = targetIndex(pointerY - shift);
}

function autoScroll(time: number): void {
  if (dragIndex.value === null) return;
  const elapsed = lastFrame ? Math.min(32, time - lastFrame) : 16;
  lastFrame = time;
  const viewport = window.visualViewport;
  const viewportTop = viewport?.offsetTop ?? 0;
  const viewportBottom = viewportTop + (viewport?.height ?? window.innerHeight);
  for (const container of scrollParents) {
    const isPage = container === document.scrollingElement;
    if (isPage && getComputedStyle(document.body).overflowY === 'hidden') continue;
    if (container.scrollHeight <= container.clientHeight + 1) continue;
    const bounds = container.getBoundingClientRect();
    const top = isPage ? viewportTop : Math.max(viewportTop, bounds.top);
    const bottom = isPage ? viewportBottom : Math.min(viewportBottom, bounds.bottom);
    const edge = Math.min(64, (bottom - top) / 3);
    if (edge <= 0) continue;
    const intensity =
      pointerY < top + edge
        ? -(top + edge - pointerY) / edge
        : pointerY > bottom - edge
          ? (pointerY - bottom + edge) / edge
          : 0;
    const speed = Math.sign(intensity) * Math.min(1, Math.abs(intensity)) ** 2;
    if (!speed) continue;
    const before = container.scrollTop;
    container.scrollTo({
      top: before + Math.sign(speed) * Math.max(1, Math.abs(speed) * elapsed * 0.85),
      behavior: 'instant',
    });
    if (container.scrollTop !== before) break;
  }
  updatePosition();
  scrollFrame = requestAnimationFrame(autoScroll);
}

function onPointerDown(index: number, event: PointerEvent): void {
  if (!event.isPrimary || event.button !== 0 || dragIndex.value !== null) return;
  const handle = event.currentTarget;
  if (!(handle instanceof HTMLButtonElement)) return;
  const rows = elements();
  const row = rows[index];
  if (row === undefined) return;
  dragRects = rows.map((item) => {
    const rect = item.getBoundingClientRect();
    return { top: rect.top, height: rect.height };
  });
  const rowRect = dragRects[index];
  const nextRect = dragRects[index + 1] ?? dragRects[index - 1];
  dragStep.value =
    nextRect === undefined || rowRect === undefined
      ? (rowRect?.height ?? 0) + 4
      : Math.abs(nextRect.top - rowRect.top);
  dismissTooltip();
  dragIndex.value = index;
  overIndex.value = index;
  pointerY = event.clientY;
  const bounds = row.getBoundingClientRect();
  pointerInset = pointerY - bounds.top;
  ghost.value = { x: bounds.left, y: bounds.top, width: bounds.width, height: bounds.height };
  initialListTop = list.value ? list.value.getBoundingClientRect().top - list.value.scrollTop : 0;
  scrollParents = scrollContainers(list.value);
  previousUserSelect = document.body.style.userSelect;
  previousCursor = document.body.style.cursor;
  activeHandle = handle;
  pointerId = event.pointerId;
  try {
    handle.setPointerCapture?.(event.pointerId);
  } catch {
    // The OS or browser may have ended the gesture before capture was acquired.
    finishDrag();
    return;
  }
  handle.focus({ preventScroll: true });
  document.body.style.userSelect = 'none';
  document.body.style.cursor = 'grabbing';
  dragEvents = new AbortController();
  const { signal } = dragEvents;
  window.addEventListener('pointermove', onPointerMove, { passive: false, capture: true, signal });
  window.addEventListener('pointerover', cancelReleasedMouse, { capture: true, signal });
  window.addEventListener('pointerup', onPointerUp, { capture: true, signal });
  window.addEventListener('pointercancel', onPointerCancel, { capture: true, signal });
  handle.addEventListener('lostpointercapture', onPointerCancel, { signal });
  window.addEventListener('keydown', onDragKeydown, { capture: true, signal });
  window.addEventListener(
    'keyup',
    (event) => {
      if (event.key === 'PrintScreen') finishDrag();
    },
    { capture: true, signal },
  );
  window.addEventListener('blur', finishDrag, { signal });
  window.addEventListener('pagehide', finishDrag, { signal });
  document.addEventListener(
    'visibilitychange',
    () => {
      if (document.visibilityState !== 'visible') finishDrag();
    },
    { signal },
  );
  scrollFrame = requestAnimationFrame(autoScroll);
  event.preventDefault();
}

function cancelReleasedMouse(event: PointerEvent): void {
  if (event.pointerId === pointerId && event.pointerType === 'mouse' && !(event.buttons & 1)) {
    finishDrag();
  }
}

function onPointerMove(event: PointerEvent): void {
  if (dragIndex.value === null || event.pointerId !== pointerId) return;
  cancelReleasedMouse(event);
  if (dragIndex.value === null) return;
  pointerY = event.clientY;
  updatePosition();
  event.preventDefault();
}

function onPointerUp(event: PointerEvent): void {
  if (event.pointerId !== pointerId || dragIndex.value === null) return;
  pointerY = event.clientY;
  updatePosition();
  const from = dragIndex.value;
  const to = overIndex.value ?? from;
  finishDrag();
  if (from !== to) move(from, to, true);
}

function onPointerCancel(event: PointerEvent): void {
  if (event.pointerId === pointerId) finishDrag();
}

function onDragKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.preventDefault();
    event.stopPropagation();
    finishDrag();
  } else if (event.key === 'PrintScreen') {
    finishDrag();
  }
}

function finishDrag(): void {
  if (pointerId === null) return;
  const captured = pointerId;
  const handle = activeHandle;
  pointerId = null;
  activeHandle = null;
  dragEvents?.abort();
  dragEvents = undefined;
  cancelAnimationFrame(scrollFrame);
  lastFrame = 0;
  scrollParents = [];
  if (handle?.hasPointerCapture?.(captured)) handle.releasePointerCapture(captured);
  dragIndex.value = null;
  overIndex.value = null;
  ghost.value = undefined;
  dragRects = [];
  document.body.style.userSelect = previousUserSelect;
  document.body.style.cursor = previousCursor;
}

function handleKeys(index: number, event: KeyboardEvent): void {
  const direction = matchesShortcut(event, 'sortUp')
    ? -1
    : matchesShortcut(event, 'sortDown')
      ? 1
      : 0;
  if (!direction || dragIndex.value !== null) return;
  event.preventDefault();
  move(index, index + direction);
}

function itemStyle(index: number): Record<string, string> | undefined {
  if (dragIndex.value === null) return undefined;
  if (index === dragIndex.value) return undefined;
  if (overIndex.value === null) return undefined;
  const from = dragIndex.value;
  const to = overIndex.value;
  if (from < to && index > from && index <= to) {
    return { transform: `translateY(-${dragStep.value}px)` };
  }
  if (from > to && index >= to && index < from) {
    return { transform: `translateY(${dragStep.value}px)` };
  }
  return undefined;
}

function setHandle(element: Element | null, index: number): void {
  if (element instanceof HTMLButtonElement) handles.value[index] = element;
}

onBeforeUnmount(finishDrag);
</script>

<template>
  <ul
    ref="list"
    v-bind="$attrs"
    class="sortable"
    :class="{ 'sortable--dragging': ghost, 'sortable--plain': plain }"
  >
    <li
      v-for="(item, index) in items"
      :key="item"
      class="sortable__item"
      :class="{
        'sortable__item--dragging': dragIndex === index,
        'sortable__item--over': overIndex === index && dragIndex !== index,
      }"
      :style="itemStyle(index)"
    >
      <button
        v-tooltip="dragIndex === null && t('sortable.move')"
        :ref="(element) => setHandle(element as Element | null, index)"
        type="button"
        class="sortable__handle"
        :aria-label="t('sortable.item', { label: props.itemLabel?.(item) ?? item })"
        :aria-describedby="instructions"
        :aria-keyshortcuts="`${shortcutAria('sortUp')} ${shortcutAria('sortDown')}`"
        @pointerdown="onPointerDown(index, $event)"
        @keydown="handleKeys(index, $event)"
      >
        <span
          class="sortable__grip"
          aria-hidden="true"
        >
          <span />
          <span />
          <span />
          <span />
          <span />
          <span />
        </span>
      </button>
      <slot
        name="leading"
        :item="item"
        :index="index"
      />
      <span
        class="sortable__label"
        v-tooltip.overflow="props.itemLabel?.(item) ?? item"
      >
        {{ props.itemLabel?.(item) ?? item }}
      </span>
      <slot
        name="actions"
        :item="item"
        :index="index"
      />
      <span
        v-if="!plain"
        class="sortable__index"
        aria-hidden="true"
      >
        {{ index + 1 }}
      </span>
    </li>
  </ul>
  <span
    :id="instructions"
    class="visually-hidden"
  >
    {{ t('sortable.keys', { up: shortcutLabel('sortUp'), down: shortcutLabel('sortDown') }) }}
  </span>
  <span
    role="status"
    class="visually-hidden"
  >
    {{ announcement }}
  </span>
  <Teleport to="body">
    <div
      v-if="ghost && dragIndex !== null"
      class="sortable__overlay"
      aria-hidden="true"
    >
      <div
        class="sortable__item sortable__ghost"
        :style="{
          left: `${ghost.x}px`,
          top: `${ghost.y}px`,
          width: `${ghost.width}px`,
          height: `${ghost.height}px`,
        }"
      >
        <span class="sortable__label">
          {{ props.itemLabel?.(items[dragIndex]!) ?? items[dragIndex] }}
        </span>
        <span
          v-if="!plain"
          class="sortable__index"
        >
          {{ dragIndex + 1 }}
        </span>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.sortable {
  display: grid;
  min-width: 0;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-4);
}
.sortable--dragging {
  overflow: clip;
}
.sortable__overlay {
  position: fixed;
  inset: 0;
  z-index: var(--z-modal);
  overflow: clip;
  pointer-events: none;
}
.sortable__item {
  position: relative;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: clamp(var(--space-4), 2%, var(--space-8));
  min-height: var(--control-size-m);
  padding: var(--space-2) var(--space-8);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  color: var(--text-1);
  transition:
    var(--theme-transition),
    transform var(--motion-control-duration) var(--motion-ease);
  will-change: transform;
}
.sortable--plain {
  gap: 0;
}

.sortable--plain .sortable__item {
  padding: 0;
  border: 0;
  border-radius: 0;
  background: transparent;
}

.sortable--plain .sortable__item + .sortable__item {
  border-block-start: var(--control-stroke) solid var(--border);
}

.sortable--plain .sortable__label {
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  letter-spacing: var(--type-body-small-emphasis-tracking);
}

.sortable--plain .sortable__handle {
  width: var(--control-size-m);
  height: var(--control-size-m);
}

.sortable__item--dragging {
  opacity: 0;
}
.sortable__ghost {
  position: absolute;
  opacity: 0.96;
  box-shadow: var(--shadow-popover);
  background: var(--card);
  transition: none;
}
.sortable__item--over {
  box-shadow: 0 var(--control-stroke-strong) 0 calc(-1 * var(--control-stroke)) var(--accent);
}
.sortable__handle {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: max(var(--icon-feature), var(--action-touch-min));
  height: max(var(--icon-feature), var(--action-touch-min));
  flex: 0 0 auto;
  border-radius: var(--radius-control-s);
  color: var(--text-3);
  cursor: grab;
  touch-action: none;
}
.sortable__handle:hover {
  background: var(--surface-hover);
  color: var(--text-1);
}
.sortable__handle:active {
  cursor: grabbing;
}
.sortable__handle:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--space-2);
}
.sortable__grip {
  display: grid;
  grid-template-columns: repeat(2, 3px);
  grid-template-rows: repeat(3, 3px);
  gap: var(--space-2);
}
.sortable__grip span {
  width: 3px;
  height: 3px;
  border-radius: var(--radius-circle);
  background: currentColor;
}
.sortable__label {
  flex: 1;
  min-width: 0;
  overflow-wrap: break-word;
}
.sortable__index {
  flex: 0 0 auto;
  color: var(--text-3);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-variant-numeric: tabular-nums;
}
</style>
