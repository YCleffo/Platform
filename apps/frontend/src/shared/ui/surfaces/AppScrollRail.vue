<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import AppScrollOverflow from './AppScrollOverflow.vue';

const props = defineProps<{
  viewport: HTMLElement | null;
  content: HTMLElement | null;
  controls: string;
  label: string;
}>();

const rail = ref<HTMLElement>();
const thumb = ref<HTMLElement>();
const viewportHeight = ref(0);
const scrollHeight = ref(0);
const scrollTop = ref(0);
const distance = computed(() => Math.max(0, scrollHeight.value - viewportHeight.value));
const progress = computed(() =>
  distance.value ? Math.min(1, scrollTop.value / distance.value) : 0,
);
const fraction = computed(() =>
  scrollHeight.value ? viewportHeight.value / scrollHeight.value : 1,
);
const visible = computed(() => !!props.content && distance.value > 1);
let drag: { pointer: number; offset: number } | undefined;

function measure(visibleHeight: number, totalHeight: number) {
  viewportHeight.value = visibleHeight;
  scrollHeight.value = totalHeight;
  scrollTop.value = Math.max(0, props.viewport?.scrollTop ?? 0);
}

watch(
  () => props.viewport,
  (viewport, _, cleanup) => {
    if (!viewport) return;
    const sync = () => {
      scrollTop.value = Math.max(0, viewport.scrollTop);
    };
    viewport.addEventListener('scroll', sync, { passive: true });
    sync();
    cleanup(() => viewport.removeEventListener('scroll', sync));
  },
);

function availableViewport(): HTMLElement | undefined {
  const viewport = props.viewport;
  if (visible.value && viewport && !viewport.closest('[data-app-scroll-locked]')) return viewport;
}

function scrollTo(viewport: HTMLElement, top: number) {
  viewport.scrollTo({ top, behavior: 'instant' });
  scrollTop.value = Math.max(0, viewport.scrollTop);
}

function move(event: PointerEvent) {
  const viewport = availableViewport();
  const track = rail.value?.getBoundingClientRect();
  const handle = thumb.value?.getBoundingClientRect();
  if (!viewport || !track || !handle || drag?.pointer !== event.pointerId) return;
  const travel = track.height - handle.height;
  if (travel > 0)
    scrollTo(viewport, ((event.clientY - track.top - drag.offset) / travel) * distance.value);
}

function start(event: PointerEvent) {
  const handle = thumb.value?.getBoundingClientRect();
  if (!availableViewport() || !rail.value || !handle || !event.isPrimary || event.button !== 0)
    return;
  event.preventDefault();
  rail.value.focus({ preventScroll: true });
  rail.value.setPointerCapture(event.pointerId);
  drag = {
    pointer: event.pointerId,
    offset: event.target === thumb.value ? event.clientY - handle.top : handle.height / 2,
  };
  move(event);
}

function finish(event: PointerEvent) {
  if (drag?.pointer === event.pointerId) drag = undefined;
}

function scrollByKey(event: KeyboardEvent) {
  const viewport = availableViewport();
  if (!viewport) return;
  const page = viewport.clientHeight;
  const line = Math.max(1, Math.round(page / 10));
  let next: number;
  switch (event.key) {
    case 'ArrowUp':
      next = viewport.scrollTop - line;
      break;
    case 'ArrowDown':
      next = viewport.scrollTop + line;
      break;
    case 'PageUp':
      next = viewport.scrollTop - page;
      break;
    case 'PageDown':
      next = viewport.scrollTop + page;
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
        ? viewport.clientHeight
        : 1;
  scrollTo(viewport, viewport.scrollTop + event.deltaY * unit);
}
</script>

<template>
  <div
    v-show="visible"
    ref="rail"
    class="app-scroll-rail"
    role="scrollbar"
    tabindex="0"
    aria-orientation="vertical"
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
    <AppScrollOverflow
      :viewport="viewport"
      :content="content"
      @measure="measure"
    />
  </div>
</template>

<style scoped>
.app-scroll-rail {
  --scroll-progress: 0;
  --scroll-visible: 100%;
  --scroll-rail-thumb-height: min(100%, max(var(--control-size-s), var(--scroll-visible)));
  position: relative;
  min-block-size: 0;
  margin-block: max(var(--space-8), var(--radius-card-m));
  touch-action: none;
  border-radius: var(--radius-circle);
}

.app-scroll-rail:focus {
  outline: none;
}

.app-scroll-rail__thumb {
  position: absolute;
  inset-block-start: calc((100% - var(--scroll-rail-thumb-height)) * var(--scroll-progress));
  inset-inline: max(0px, (100% - var(--space-4)) / 2);
  block-size: var(--scroll-rail-thumb-height);
  opacity: var(--app-scroll-reveal, 100%);
  background: var(--focus-border);
  border-radius: var(--radius-circle);
  transition: var(--theme-transition);
  cursor: grab;
}

.app-scroll-rail__thumb:hover,
.app-scroll-rail:active .app-scroll-rail__thumb {
  background: var(--accent-strong);
}

.app-scroll-rail:focus-visible .app-scroll-rail__thumb {
  inset-inline: max(0px, (100% - var(--space-8)) / 2);
}

@media (forced-colors: active) {
  .app-scroll-rail__thumb {
    forced-color-adjust: none;
    background: ButtonText;
  }
}
</style>
