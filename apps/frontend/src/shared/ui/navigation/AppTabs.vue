<script setup lang="ts">
import { computed, inject, onBeforeUnmount, ref, shallowRef, useId, useSlots, watch } from 'vue';
import { routerKey, type RouteLocationRaw } from 'vue-router';
import { useAppearance } from '@/app/appearance';
import { AppIcon } from '@/shared/ui/icons';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import AppNavLink from './AppNavLink.vue';
import { transitionTab } from './tabTransition';

defineOptions({ inheritAttrs: false });

export interface AppTabItem {
  value: string;
  label: string;
  icon?: string;
  count?: number | string;
  disabled?: boolean;
  to?: RouteLocationRaw;
}

const props = withDefaults(
  defineProps<{
    modelValue: string;
    items: readonly AppTabItem[];
    label: string;
    size?: 's' | 'm';
    scrollable?: boolean;
    panelClass?: string;
  }>(),
  { size: 'm', scrollable: false },
);

const emit = defineEmits<{
  'update:modelValue': [value: string];
}>();

const listEl = ref<HTMLElement | null>(null);
const trackEl = ref<HTMLElement | null>(null);
const indicator = shallowRef<Record<string, string>>();
const draggedTab = shallowRef<HTMLElement>();
const leftOverflow = ref(false);
const rightOverflow = ref(false);
const id = useId();
const { reducedMotion } = useAppearance();
const slots = useSlots();
const router = inject(routerKey, null);

function updateOverflow(): void {
  const list = listEl.value;
  const track = trackEl.value;
  if (!list || !track) return;
  const viewport = list.getBoundingClientRect();
  const content = track.getBoundingClientRect();
  leftOverflow.value = content.left < viewport.left - 1;
  rightOverflow.value = content.right > viewport.right + 1;
}

function tabId(value: string): string {
  return `${id}-tab-${encodeURIComponent(value)}`;
}

function panelId(value: string): string {
  return `${id}-panel-${encodeURIComponent(value)}`;
}

const isNavigation = computed(
  () => props.items.length > 0 && props.items.every((item) => item.to !== undefined),
);

const selectedValue = computed(() => {
  if (props.items.some((item) => item.value === props.modelValue && !item.disabled)) {
    return props.modelValue;
  }
  return isNavigation.value ? '' : (props.items.find((item) => !item.disabled)?.value ?? '');
});
// A guard can refuse navigation. Route tabs follow the actual visible page.
const indicatorValue = computed(() =>
  isNavigation.value
    ? selectedValue.value
    : (draggedTab.value?.dataset.tabValue ?? selectedValue.value),
);

function tabbable(item: AppTabItem): boolean {
  return !item.disabled && item.value === selectedValue.value;
}

let selection = 0;
onBeforeUnmount(() => {
  selection++;
});
function select(item: AppTabItem, live = false): void {
  if (isNavigation.value || item.disabled) return;
  const request = ++selection;
  const previous = props.modelValue;
  if (item.value === previous) return;
  const update = () => {
    if (request !== selection || props.modelValue !== previous) return;
    if (props.items.some((candidate) => candidate.value === item.value && !candidate.disabled)) {
      emit('update:modelValue', item.value);
    }
  };
  if (live || reducedMotion.value || slots.panel) update();
  else transitionTab(update);
}

interface TabGesture {
  pointer: number;
  x: number;
  y: number;
  tab: HTMLElement;
  initialValue: string;
  initialPath?: string;
  pushed: boolean;
}
let gesture: TabGesture | undefined;
let suppressClick = false;

function onPointerDown(event: PointerEvent): void {
  if (
    !event.isPrimary ||
    event.button !== 0 ||
    event.ctrlKey ||
    event.metaKey ||
    event.altKey ||
    event.shiftKey
  )
    return;
  suppressClick = false;
  const tab =
    event.target instanceof Element
      ? event.target.closest<HTMLElement>('[data-tab-value]:not(:disabled, [aria-disabled="true"])')
      : null;
  if (
    !tab ||
    (event.pointerType === 'touch' &&
      (leftOverflow.value || rightOverflow.value) &&
      tab.dataset.tabValue !== selectedValue.value)
  )
    return;
  gesture = {
    pointer: event.pointerId,
    x: event.clientX,
    y: event.clientY,
    tab,
    initialValue: selectedValue.value,
    pushed: false,
    initialPath: isNavigation.value ? router?.currentRoute.value.fullPath : undefined,
  };
}

function onPointerMove(event: PointerEvent): void {
  const track = trackEl.value;
  if (!track || gesture?.pointer !== event.pointerId) return;
  const dx = Math.abs(event.clientX - gesture.x);
  const dy = Math.abs(event.clientY - gesture.y);
  const previous = draggedTab.value;
  if (!previous) {
    if (dy >= 8 && dy > dx) {
      gesture = undefined;
      return;
    }
    if (dx < 8 || dx <= dy) return;
    track.setPointerCapture?.(event.pointerId);
    suppressClick = true;
  }
  const target = tabAt(event) ?? previous ?? gesture.tab;
  if (target === previous) return;
  draggedTab.value = target;
  revealTab(target.getBoundingClientRect());
  updateOverflow();
  const item = props.items.find(({ value }) => value === target.dataset.tabValue);
  if (!item || item.disabled) return;
  if (!isNavigation.value) {
    select(item, true);
    return;
  }
  if (!router || !item.to || !gesture.initialPath) return;
  const initial = item.value === gesture.initialValue;
  if (!previous && initial) return;
  // One continuous drag is one navigation. Keep normal route guards, skip the
  // click transition, and restore the original query and hash on a reversal.
  const to = initial ? gesture.initialPath : item.to;
  if (initial || gesture.pushed) {
    void router.replace(to);
  } else {
    const current = gesture;
    void router.push(to).then((failure) => {
      if (!failure) current.pushed = true;
    });
  }
}

function tabAt(event: PointerEvent): HTMLElement | undefined {
  const viewport = listEl.value?.getBoundingClientRect();
  if (
    !viewport ||
    event.clientY < viewport.top ||
    event.clientY > viewport.bottom ||
    event.clientX < viewport.left ||
    event.clientX > viewport.right
  )
    return;
  const tabs =
    trackEl.value?.querySelectorAll<HTMLElement>(
      '[data-tab-value]:not(:disabled, [aria-disabled="true"])',
    ) ?? [];
  return Array.from(tabs).find((tab) => {
    const bounds = tab.getBoundingClientRect();
    return event.clientX >= bounds.left && event.clientX <= bounds.right;
  });
}

function endPointer(event: PointerEvent, commit = false): void {
  if (gesture?.pointer !== event.pointerId) return;
  finishGesture(commit);
}

function finishGesture(commit: boolean): void {
  const start = gesture;
  const target = draggedTab.value;
  gesture = undefined;
  draggedTab.value = undefined;
  if (!start || !target) return;
  const returned = target.dataset.tabValue === start.initialValue;
  if (commit && !returned) {
    target.focus({ preventScroll: true });
    return;
  }
  if (start.initialPath && router) {
    // Discard the extra history step on a reversal or cancellation. If a
    // guard is still pending, replacing the initial URL cancels that request.
    if (start.pushed) router.back();
    else void router.replace(start.initialPath);
  } else if (!commit) {
    const original = props.items.find((item) => item.value === start.initialValue);
    if (original) select(original, true);
  }
  start.tab.focus({ preventScroll: true });
}

function onLostPointerCapture(event: PointerEvent): void {
  // Touch initially captures at the pressed label before capture moves to the track.
  if (event.target === event.currentTarget) endPointer(event);
}

function onClickCapture(event: MouseEvent): void {
  if (!suppressClick || event.detail === 0) return;
  suppressClick = false;
  event.preventDefault();
  event.stopPropagation();
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' && draggedTab.value && gesture) {
    event.preventDefault();
    const pointer = gesture.pointer;
    finishGesture(false);
    if (trackEl.value?.hasPointerCapture?.(pointer)) trackEl.value.releasePointerCapture(pointer);
    return;
  }
  if (isNavigation.value || event.defaultPrevented) return;
  if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
  if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
  const buttons = Array.from(
    listEl.value?.querySelectorAll<HTMLButtonElement>(
      '[role="tab"]:not(:disabled):not([aria-disabled="true"])',
    ) ?? [],
  );
  if (buttons.length === 0) return;
  const current = buttons.indexOf(event.target as HTMLButtonElement);
  if (current < 0) return;
  const last = buttons.length - 1;
  let target = current;
  if (event.key === 'Home') target = 0;
  else if (event.key === 'End') target = last;
  else if (event.key === 'ArrowLeft') target = current <= 0 ? last : current - 1;
  else target = current >= last ? 0 : current + 1;
  event.preventDefault();
  const button = buttons[target];
  if (button === undefined) return;
  button.focus({ preventScroll: true });
  revealTab(button.getBoundingClientRect());
  updateOverflow();
  const value = button.dataset.tabValue;
  const item = props.items.find((candidate) => candidate.value === value);
  if (item) select(item);
}

function revealTab(tab: DOMRect): void {
  const list = listEl.value;
  if (!list || list.scrollWidth <= list.clientWidth) return;
  const edge = list.getBoundingClientRect();
  // If the current language or available width now fits the whole prefix, restore
  // the first label instead of leaving a few of its letters outside the viewport.
  if (list.scrollLeft > 0 && tab.right + list.scrollLeft <= edge.right + 0.5) list.scrollLeft = 0;
  else if (tab.left < edge.left) list.scrollLeft += tab.left - edge.left;
  else if (tab.right > edge.right) list.scrollLeft += tab.right - edge.right;
}

function positionIndicator(reveal = false): void {
  const track = trackEl.value;
  const active = track?.querySelector<HTMLElement>('.app-tabs__tab--active');
  if (!track || !active) {
    indicator.value = undefined;
    updateOverflow();
    return;
  }
  const tab = active.getBoundingClientRect();
  const origin = track.getBoundingClientRect();
  indicator.value = {
    '--tab-x': `${tab.left - origin.left}px`,
    '--tab-y': `${tab.top - origin.top}px`,
    '--tab-width': `${tab.width}px`,
    '--tab-height': `${tab.height}px`,
  };
  if (reveal) revealTab(tab);
  updateOverflow();
}

let lastGeometry = '';
function onTabResize(): void {
  const list = listEl.value;
  const active = trackEl.value?.querySelector<HTMLElement>('.app-tabs__tab--active');
  const geometry = [
    list?.clientWidth,
    list?.scrollWidth,
    active?.offsetLeft,
    active?.offsetWidth,
  ].join(':');
  // Replacing an equal set of options must not undo a deliberate horizontal scroll.
  positionIndicator(!gesture && geometry !== lastGeometry);
  lastGeometry = geometry;
}

const enteringPanel = ref('');
watch(selectedValue, (value) => {
  enteringPanel.value = value;
});
watch(
  [trackEl, indicatorValue, () => props.scrollable],
  () => positionIndicator(!draggedTab.value),
  {
    flush: 'post',
  },
);
watch(
  [trackEl, () => props.items],
  ([track], _previous, onCleanup) => {
    positionIndicator();
    if (!track || typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(onTabResize);
    observer.observe(track);
    if (listEl.value) observer.observe(listEl.value);
    track.querySelectorAll('.app-tabs__tab').forEach((tab) => observer.observe(tab));
    onCleanup(() => observer.disconnect());
  },
  { flush: 'post' },
);
</script>

<template>
  <component
    :is="isNavigation ? 'nav' : 'div'"
    v-bind="$attrs"
    class="app-segmented-track app-tabs"
    :class="[
      `app-tabs--${size}`,
      { 'app-tabs--scrollable': scrollable, 'app-tabs--dragging': draggedTab },
    ]"
    :data-overflow-left="leftOverflow || undefined"
    :data-overflow-right="rightOverflow || undefined"
    :role="isNavigation ? undefined : 'tablist'"
    :aria-label="label"
    @keydown="onKeydown"
  >
    <AppScrollArea
      v-model:element="listEl"
      v-slot="{ viewport }"
      :rail="false"
      horizontal
      hide-scrollbar
    >
      <div
        v-bind="viewport"
        class="app-tabs__scroll"
        @scroll.passive="updateOverflow"
      >
        <div
          ref="trackEl"
          class="app-tabs__track"
          role="presentation"
          @pointerdown="onPointerDown"
          @pointermove="onPointerMove"
          @pointerup="endPointer($event, true)"
          @pointercancel="endPointer($event)"
          @lostpointercapture="onLostPointerCapture"
          @pointerleave="!draggedTab && endPointer($event)"
          @click.capture="onClickCapture"
          @dragstart.prevent
        >
          <span
            v-show="indicator"
            class="app-segmented-indicator app-tabs__indicator"
            :style="indicator"
            aria-hidden="true"
          />
          <component
            :is="isNavigation ? (item.disabled ? 'span' : AppNavLink) : 'button'"
            v-for="item in items"
            :key="item.value"
            :id="!isNavigation && $slots.panel ? tabId(item.value) : undefined"
            :to="isNavigation && !item.disabled ? item.to : undefined"
            :current="isNavigation && !item.disabled ? item.value === selectedValue : undefined"
            :fade="
              (isNavigation && !item.disabled && !reducedMotion && item.value !== selectedValue) ||
              undefined
            "
            :type="!isNavigation ? 'button' : undefined"
            :role="isNavigation ? (item.disabled ? 'link' : undefined) : 'tab'"
            class="app-tabs__tab"
            :class="{ 'app-tabs__tab--active': item.value === indicatorValue }"
            :data-tab-value="item.value"
            :aria-selected="
              isNavigation ? undefined : item.value === selectedValue ? 'true' : 'false'
            "
            :aria-controls="!isNavigation && $slots.panel ? panelId(item.value) : undefined"
            :disabled="!isNavigation ? item.disabled : undefined"
            :aria-disabled="isNavigation && item.disabled ? 'true' : undefined"
            :tabindex="isNavigation ? undefined : tabbable(item) ? 0 : -1"
            @click="select(item)"
          >
            <AppIcon
              v-if="item.icon"
              :name="item.icon"
              size="var(--icon-s)"
            />
            <span class="app-tabs__label">{{ item.label }}</span>
            <span
              v-if="item.count !== undefined && item.count !== '' && item.count !== 0"
              class="app-tabs__count"
            >
              {{ item.count }}
            </span>
          </component>
        </div>
      </div>
    </AppScrollArea>
  </component>
  <template v-if="!isNavigation && $slots.panel">
    <div
      v-for="item in items"
      :id="panelId(item.value)"
      :key="item.value"
      role="tabpanel"
      :aria-labelledby="tabId(item.value)"
      :hidden="selectedValue !== item.value"
      :class="[panelClass, { 'app-tabs__panel--enter': enteringPanel === item.value }]"
    >
      <slot
        v-if="selectedValue === item.value"
        name="panel"
        :value="item.value"
      />
    </div>
  </template>
</template>

<style scoped>
.app-tabs {
  --app-tabs-indicator-duration: var(--motion-tab-duration);
  --tab-hit-inset: 0px;
  padding: var(--space-2);
  position: relative;
  min-width: 0;
  max-width: 100%;
}

.app-tabs__scroll {
  min-width: 0;
  margin-block: calc(-1 * var(--tab-hit-inset));
}

.app-tabs__track {
  position: relative;
  isolation: isolate;
  display: flex;
  min-inline-size: 100%;
  inline-size: max-content;
  align-items: stretch;
}

.app-tabs:not([data-overflow-left], [data-overflow-right]) .app-tabs__track,
.app-tabs__tab--active {
  touch-action: pan-y pinch-zoom;
}

.app-tabs__indicator {
  --tab-x: 0px;
  --tab-y: 0px;
  --tab-width: 0px;
  --tab-height: 0px;
  z-index: -1;
  top: var(--tab-hit-inset);
  left: 0;
  inline-size: var(--tab-width);
  block-size: calc(var(--tab-height) - 2 * var(--tab-hit-inset));
  border-radius: var(--radius-control-s);
  transform: translate3d(var(--tab-x), var(--tab-y), 0);
  transition:
    var(--theme-transition),
    transform var(--app-tabs-indicator-duration) var(--motion-segment-ease),
    inline-size var(--app-tabs-indicator-duration) var(--motion-segment-ease),
    block-size var(--app-tabs-indicator-duration) var(--motion-segment-ease);
}

.app-tabs--dragging {
  --app-tabs-indicator-duration: var(--motion-fast-duration);
}

.app-tabs--dragging .app-tabs__tab {
  cursor: grabbing;
  transition: none;
}

.app-tabs__panel--enter:not([hidden]) {
  animation: app-tab-enter var(--motion-tab-duration) var(--motion-ease) both;
}

@keyframes app-tab-enter {
  from {
    opacity: 0.55;
    translate: 0 var(--space-4);
  }
}

.app-tabs__tab {
  display: inline-flex;
  flex: 1 0 auto;
  align-items: center;
  justify-content: center;
  gap: var(--space-6);
  min-width: 0;
  min-height: var(--control-h-s);
  padding: var(--space-2) var(--space-8);
  border: 0;
  border-radius: var(--radius-control-s);
  background: transparent;
  color: var(--text-2);
  font-size: var(--type-body-small-emphasis-size);
  letter-spacing: var(--type-body-small-emphasis-tracking);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  text-align: center;
  cursor: pointer;
  white-space: nowrap;
  transition: var(--theme-transition);
}

.app-tabs--s .app-tabs__tab {
  min-height: var(--control-size-xs);
  padding-inline: var(--space-6);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.app-tabs__label {
  min-width: 0;
}

.app-tabs:not(.app-tabs--dragging)
  .app-tabs__tab:hover:not(.app-tabs__tab--active, :disabled, [aria-disabled='true']) {
  background-color: var(--surface-hover);
  color: var(--text-1);
}

.app-tabs__tab--active {
  color: var(--accent-text);
}

.app-tabs:not(.app-tabs--dragging) .app-tabs__tab:active:not(:disabled, [aria-disabled='true']) {
  background-color: var(--accent-soft-2);
  color: var(--accent-text);
}

.app-tabs__tab:is(:disabled, [aria-disabled='true']) {
  opacity: 0.55;
  cursor: not-allowed;
}

.app-tabs__tab:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.app-tabs__count {
  min-width: var(--icon-control);
  padding: 0 var(--space-4);
  border-radius: var(--radius-badge-pill);
  background: var(--surface-2);
  color: var(--text-1);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  text-align: center;
}

.app-tabs--scrollable .app-tabs__tab {
  flex: 0 0 auto;
}

@media (pointer: coarse) {
  /* Keep the 44px hit area and trim only the visible capsule. */
  .app-tabs {
    --tab-hit-inset: var(--space-6);
  }

  .app-tabs__tab,
  .app-tabs--s .app-tabs__tab {
    min-width: var(--action-touch-min);
    min-height: var(--action-touch-min);
    border-block: var(--tab-hit-inset) solid transparent;
    background-clip: padding-box;
  }
}
</style>
