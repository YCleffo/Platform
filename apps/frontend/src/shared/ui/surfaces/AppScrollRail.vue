<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue';

const props = defineProps<{
  viewport: HTMLElement | null;
  horizontal?: boolean;
  size: number;
  total: number;
  controls: string;
  label: string;
}>();

const rail = ref<HTMLElement>();
const thumb = ref<HTMLElement>();
const position = ref(0);
const distance = computed(() => Math.max(0, props.total - props.size));
const progress = computed(() =>
  distance.value ? Math.min(1, position.value / distance.value) : 0,
);
const fraction = computed(() => (props.total ? props.size / props.total : 1));
const visible = computed(() => !!props.viewport && distance.value > 1);
const drag = shallowRef<{ pointer: number; offset: number }>();

function syncPosition(viewport: HTMLElement) {
  position.value = Math.max(0, props.horizontal ? viewport.scrollLeft : viewport.scrollTop);
}

watch(
  () => props.viewport,
  (viewport, _, cleanup) => {
    if (!viewport) return;
    const sync = () => syncPosition(viewport);
    viewport.addEventListener('scroll', sync, { passive: true });
    sync();
    cleanup(() => viewport.removeEventListener('scroll', sync));
  },
  { immediate: true },
);

function availableViewport(): HTMLElement | undefined {
  const viewport = props.viewport;
  if (visible.value && viewport && !viewport.closest('[data-app-scroll-locked]')) return viewport;
}

function scrollTo(viewport: HTMLElement, offset: number) {
  const axis = props.horizontal ? 'left' : 'top';
  viewport.scrollTo({ [axis]: offset, behavior: 'instant' });
  syncPosition(viewport);
}

function fromStart(event: PointerEvent, rect: DOMRect) {
  return props.horizontal ? event.clientX - rect.left : event.clientY - rect.top;
}

function move(event: PointerEvent) {
  const viewport = availableViewport();
  const track = rail.value?.getBoundingClientRect();
  const handle = thumb.value?.getBoundingClientRect();
  const activeDrag = drag.value;
  if (!viewport || !track || !handle || activeDrag?.pointer !== event.pointerId) return;
  const dimension = props.horizontal ? 'width' : 'height';
  const travel = track[dimension] - handle[dimension];
  if (travel > 0)
    scrollTo(viewport, ((fromStart(event, track) - activeDrag.offset) / travel) * distance.value);
}

function start(event: PointerEvent) {
  const viewport = availableViewport();
  const track = rail.value?.getBoundingClientRect();
  const handle = thumb.value?.getBoundingClientRect();
  if (!viewport || !rail.value || !track || !handle || !event.isPrimary || event.button !== 0)
    return;
  event.preventDefault();
  rail.value.focus({ preventScroll: true });
  rail.value.setPointerCapture(event.pointerId);
  syncPosition(viewport);
  const dimension = props.horizontal ? 'width' : 'height';
  const onThumb = event.target === thumb.value;
  const travel = track[dimension] - handle[dimension];
  drag.value = {
    pointer: event.pointerId,
    // Use the current scroll offset even while the painted thumb is catching up.
    offset: onThumb ? fromStart(event, track) - travel * progress.value : handle[dimension] / 2,
  };
  if (!onThumb) move(event);
}

function finish(event: PointerEvent) {
  if (drag.value?.pointer === event.pointerId) drag.value = undefined;
}

function scrollByKey(event: KeyboardEvent) {
  const viewport = availableViewport();
  if (!viewport) return;
  const page = props.size;
  syncPosition(viewport);
  const line = Math.max(1, Math.round(page / 10));
  let next: number;
  switch (event.key) {
    case props.horizontal ? 'ArrowLeft' : 'ArrowUp':
      next = position.value - line;
      break;
    case props.horizontal ? 'ArrowRight' : 'ArrowDown':
      next = position.value + line;
      break;
    case 'PageUp':
      next = position.value - page;
      break;
    case 'PageDown':
      next = position.value + page;
      break;
    case 'Home':
      next = 0;
      break;
    case 'End':
      next = distance.value;
      break;
    default:
      return;
  }
  event.preventDefault();
  scrollTo(viewport, next);
}

function scrollByWheel(event: WheelEvent) {
  const viewport = availableViewport();
  if (!viewport || event.ctrlKey) return;
  event.preventDefault();
  const unit =
    event.deltaMode === 1
      ? parseFloat(getComputedStyle(viewport).lineHeight) || 1
      : event.deltaMode === 2
        ? props.size
        : 1;
  const delta = props.horizontal ? event.deltaX || event.deltaY : event.deltaY;
  syncPosition(viewport);
  scrollTo(viewport, position.value + delta * unit);
}
</script>

<template>
  <div
    v-show="visible"
    ref="rail"
    class="app-scroll-rail"
    :class="{ 'app-scroll-rail--dragging': drag }"
    role="scrollbar"
    tabindex="0"
    :aria-orientation="horizontal ? 'horizontal' : 'vertical'"
    :aria-label="label"
    :aria-controls="controls"
    :aria-valuenow="Math.round(progress * 100)"
    :style="{ '--scroll-progress': progress, '--scroll-visible': `${fraction * 100}%` }"
    @pointerdown="start"
    @pointermove="move"
    @pointerup="finish"
    @pointercancel="finish"
    @lostpointercapture="finish"
    @keydown="scrollByKey"
    @wheel="scrollByWheel"
  >
    <span
      ref="thumb"
      class="app-scroll-rail__thumb"
      aria-hidden="true"
    />
  </div>
</template>

<style scoped>
.app-scroll-rail {
  --scroll-progress: 0;
  --scroll-visible: 100%;
  --scroll-thumb-size: min(100%, max(var(--control-size-s), var(--scroll-visible)));
  --scroll-thumb-start: calc((100% - var(--scroll-thumb-size)) * var(--scroll-progress));
  --scroll-thumb-inset: max(0px, (100% - var(--space-4)) / 2);
  position: relative;
  min-block-size: 0;
  touch-action: none;
  border-radius: var(--radius-circle);
}

.app-scroll-rail[aria-orientation='vertical'] {
  margin-block: max(var(--space-8), var(--radius-card-m));
}

.app-scroll-rail[aria-orientation='horizontal'] {
  margin-inline: max(var(--space-8), var(--radius-card-m));
}

.app-scroll-rail:focus {
  outline: none;
}

.app-scroll-rail__thumb {
  position: absolute;
  opacity: var(--app-scroll-reveal, 100%);
  background: var(--focus-border);
  border-radius: var(--radius-circle);
  transition: var(--theme-transition);
  cursor: grab;
}

@media (hover: hover) and (pointer: fine) {
  .app-scroll-rail:not(.app-scroll-rail--dragging) .app-scroll-rail__thumb {
    transition:
      var(--theme-transition),
      inset-block-start var(--motion-gesture-follow-duration) var(--motion-ease),
      inset-inline-start var(--motion-gesture-follow-duration) var(--motion-ease);
  }
}

.app-scroll-rail[aria-orientation='vertical'] .app-scroll-rail__thumb {
  inset-block-start: var(--scroll-thumb-start);
  inset-inline: var(--scroll-thumb-inset);
  block-size: var(--scroll-thumb-size);
}

.app-scroll-rail[aria-orientation='horizontal'] .app-scroll-rail__thumb {
  inset-inline-start: var(--scroll-thumb-start);
  inset-block: var(--scroll-thumb-inset);
  inline-size: var(--scroll-thumb-size);
}

.app-scroll-rail__thumb:hover,
.app-scroll-rail:active .app-scroll-rail__thumb {
  background: var(--accent-strong);
}

.app-scroll-rail:focus-visible {
  --scroll-thumb-inset: max(0px, (100% - var(--space-8)) / 2);
}

@media (forced-colors: active) {
  .app-scroll-rail__thumb {
    forced-color-adjust: none;
    background: ButtonText;
  }
}
</style>
